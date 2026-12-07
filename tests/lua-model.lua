-- Run the real transition script in Lua with a minimal Redis command model.
-- This is NOT a Redis integration test; expiration, ordering and failures of
-- the real Redis server must also be exercised by the integration suite.
local now, store, comparisons = 0, {}, 0
local function same(expected, actual)
    comparisons = comparisons + 1
    assert(expected == actual, 'expected ' .. tostring(expected) .. ', got ' .. tostring(actual))
end
local function live(key)
    local state = store[key]
    if state and state.expiry and state.expiry <= now then store[key] = nil; state = nil end
    return state
end
local function sorted(entries)
    local result = {}
    for id, score in pairs(entries) do result[#result + 1] = {id, score} end
    table.sort(result, function(a, b) return a[2] == b[2] and a[1] < b[1] or a[2] < b[2] end)
    return result
end
local function decimal(n) return string.format('%.0f', n) end
local failExpiry, failCleanup = false, false
local denied = {}
local redis = {}
function redis.acl_check_cmd(command, ...) return not denied[command] end
function redis.error_reply(message) return {err = message} end
function redis.call(command, key, a, b, c)
    if denied[command] then error('injected ACL denial: ' .. command) end
    if failCleanup and command == 'ZREM' then error('injected cleanup failure') end
    if command == 'TIME' then return {decimal(math.floor(now / 1000)), decimal((now % 1000) * 1000)} end
    local state = live(key)
    local entries = state and state.entries or {}
    if command == 'ZCARD' then local n = 0; for _ in pairs(entries) do n = n + 1 end; return n end
    if command == 'ZSCORE' then return entries[a] and decimal(entries[a]) or false end
    if command == 'ZREMRANGEBYSCORE' then
        local removed = 0
        local lower = a == '-inf' and -math.huge or assert(tonumber(a), 'unsupported lower score bound')
        local upper = b == '+inf' and math.huge or assert(tonumber(b), 'unsupported upper score bound')
        for id, score in pairs(entries) do
            if score >= lower and score <= upper then entries[id] = nil; removed = removed + 1 end
        end
        if next(entries) == nil then store[key] = nil end
        return removed
    end
    if command == 'ZRANGE' or command == 'ZREVRANGE' then
        local values = sorted(entries)
        local value = command == 'ZRANGE' and values[1] or values[#values]
        if not value then return {} end
        return c == 'WITHSCORES' and {value[1], decimal(value[2])} or {value[1]}
    end
    if command == 'ZADD' then
        local existed = entries[c] ~= nil
        if (a == 'NX' and existed) or (a == 'XX' and not existed) then return 0 end
        if not state then state = {entries = entries}; store[key] = state end
        entries[c] = tonumber(b)
        return existed and 0 or 1
    end
    if command == 'ZREM' then
        if entries[a] == nil then return 0 end
        entries[a] = nil
        if next(entries) == nil then store[key] = nil end
        return 1
    end
    if command == 'PEXPIREAT' then
        if failExpiry then error('injected expiry command failure') end
        if not state then return 0 end
        state.expiry = tonumber(a)
        if state.expiry <= now then store[key] = nil end
        return 1
    end
    error('Unexpected Redis command: ' .. tostring(command))
end
function redis.pcall(...)
    local ok, result = pcall(redis.call, ...)
    if not ok then return redis.error_reply(result) end
    return result
end
local env = setmetatable({redis = redis, tonumber = function(value)
    local n = tonumber(value); return n and n + 0.0 or nil
end}, {__index = _G})
local script = assert(loadfile('resources/lease.lua', 't', env))
local function execute(key, op, id, ttl)
    env.KEYS = {key}; env.ARGV = {op, id, decimal(ttl or 0)}
    local ok, result = pcall(script)
    if not ok then error('contract invocation failed: ' .. tostring(result)) end
    if type(result) == 'table' and result.err then error('contract invocation failed: ' .. result.err) end
    return result
end
local function owner(n, shared) return (shared and 's:' or 'x:') .. string.format('%064x', n) end
local function reset() now = 0; store = {}; denied = {}; failExpiry = false; failCleanup = false end
-- Literal boundaries, duplicate replay detection, renewal and stale owners.
local a, b, c = owner(1, true), owner(2, true), owner(3, false)
reset()
same(1, execute('key', 'acquire', a, 10))
same(1, execute('key', 'acquire', b, 20))
same(4, execute('key', 'acquire', a, 10))
same(0, execute('key', 'acquire', c, 10))
now = 9; same(1, execute('key', 'held', a))
now = 10; same(0, execute('key', 'renew', a, 100)); same(0, execute('key', 'release', a))
same(1, execute('key', 'renew', b, 3))
now = 12; same(0, execute('key', 'acquire', c, 1))
now = 13; same(1, execute('key', 'acquire', c, 10)); same(0, execute('key', 'release', b)); same(1, execute('key', 'held', c))
same(4, execute('key', 'acquire', c, 10)); same(1, execute('key', 'release', c)); same(0, execute('key', 'release', c))
reset()
for i = 1, 1024 do same(1, execute('cap', 'acquire', owner(i, true), 10)) end
same(2, execute('cap', 'acquire', owner(1025, true), 10)); same(0, execute('cap', 'acquire', c, 10))
now = 10; same(1, execute('cap', 'acquire', c, 1))
reset()
now = 9007199254740990
same(3, execute('limit', 'acquire', c, 2)); same(1, execute('limit', 'acquire', c, 1))
now = 9007199254740991; same(0, execute('limit', 'held', c))
reset()
same(1, execute('fault', 'acquire', a, 100))
failExpiry = true
local ok = pcall(execute, 'fault', 'acquire', b, 200)
same(false, ok)
failExpiry = false
same(1, execute('fault', 'held', a))
now = 99; same(1, execute('fault', 'held', a))
now = 100; same(1, execute('fault', 'acquire', c, 10))
-- Permission errors must be detected before the requested grant or renewal writes.
for _, command in ipairs({'ZADD', 'ZREVRANGE', 'PEXPIREAT', 'ZREM'}) do
    reset()
    denied[command] = true
    same(5, execute('acl', 'acquire', c, 100))
    same(nil, store.acl)
    denied[command] = nil
    same(1, execute('acl', 'acquire', a, 10))
    if command ~= 'ZREM' then
        denied[command] = true
        same(5, execute('acl', 'renew', a, 100))
        denied[command] = nil
        now = 10
        same(0, execute('acl', 'held', a))
    end
end
-- Post-write server errors stay errors; rollback is best-effort and confined
-- to the attempted owner, never an unrelated confirmed shared grant.
reset()
failExpiry = true
same(false, pcall(execute, 'fresh', 'acquire', c, 100))
failExpiry = false
same(nil, store.fresh)
same(1, execute('fresh', 'acquire', a, 100))
failExpiry = true
same(false, pcall(execute, 'fresh', 'acquire', b, 200))
failExpiry = false
same(1, execute('fresh', 'held', a))
same(0, execute('fresh', 'held', b))
failExpiry = true
same(false, pcall(execute, 'fresh', 'renew', a, 10))
failExpiry = false
now = 10
same(1, execute('fresh', 'held', a))
now = 100
same(0, execute('fresh', 'held', a))
reset()
failExpiry = true; failCleanup = true
same(false, pcall(execute, 'orphan', 'acquire', c, 10))
failExpiry = false; failCleanup = false
now = 10
same(1, execute('orphan', 'acquire', a, 100))
same(0, execute('orphan', 'held', c))
-- Randomized independent oracle: logical grant IDs and absolute expiry.
local operations = 0
for seed = 1, 100 do
    reset(); math.randomseed(seed)
    local owners, sequence = {}, 0
    for step = 1, 1000 do
        operations = operations + 1
        now = now + math.random(0, 3)
        local key = 'key:' .. math.random(1, 5)
        local op = math.random(1, 4)
        if op == 1 or sequence == 0 then
            sequence = sequence + 1
            local shared, ttl = math.random(0, 1) == 1, math.random(1, 100)
            local id = owner(sequence, shared)
            local conflict = false
            for _, record in pairs(owners) do
                if record.key == key and record.expiry > now and (not shared or not record.shared) then conflict = true; break end
            end
            same(conflict and 0 or 1, execute(key, 'acquire', id, ttl))
            owners[sequence] = {id = id, key = key, shared = shared, expiry = conflict and 0 or now + ttl}
        else
            local record = owners[math.random(1, sequence)]
            local held = record.expiry > now
            if op == 2 then
                same(held and 1 or 0, execute(record.key, 'held', record.id))
            elseif op == 3 then
                local ttl = math.random(1, 100)
                same(held and 1 or 0, execute(record.key, 'renew', record.id, ttl))
                if held then record.expiry = now + ttl end
            else
                same(held and 1 or 0, execute(record.key, 'release', record.id))
                if held then record.expiry = 0 end
            end
        end
    end
end
print('PASS ' .. operations .. ' model operations, ' .. comparisons .. ' comparisons')
