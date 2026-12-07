#!lua
-- Redis 7+: one sorted set per key. Member is a unique mode-tagged owner ID;
-- score is its absolute expiry in integer milliseconds. Return codes:
-- 0 contention/lost, 1 success, 2 capacity, 3 invalid input/state (no grant),
-- 4 duplicate stored owner identity (possibly an unconfirmed earlier acquisition),
-- 5 insufficient permissions for the requested grant or renewal.
local key = KEYS[1]
local op, member, ttlText = ARGV[1], ARGV[2], ARGV[3]
local maxTtl, cap, maxInteger = 604800000, 1024, 9007199254740991
local function validMember(value)
    return type(value) == 'string' and #value == 66 and string.match(value, '^[sx]:[0-9a-f]+$') ~= nil
end
local function integer(value)
    local n = tonumber(value)
    if n == nil or n < 0 or n > maxInteger or n ~= math.floor(n) then return nil end
    return n
end
local function decimal(n) return string.format('%.0f', n) end
if #KEYS ~= 1 or #ARGV ~= 3 or not validMember(member) then return 3 end
if op ~= 'acquire' and op ~= 'held' and op ~= 'renew' and op ~= 'release' then return 3 end
local ttl = integer(ttlText)
if ttl == nil or ttlText ~= decimal(ttl) then return 3 end
if op == 'acquire' or op == 'renew' then
    if ttl < 1 or ttl > maxTtl then return 3 end
elseif ttl ~= 0 then return 3 end
local time = redis.call('TIME')
local seconds, micros = integer(time[1]), integer(time[2])
if seconds == nil or micros == nil or micros >= 1000000 or seconds > math.floor(maxInteger / 1000) then return 3 end
local now = seconds * 1000 + math.floor(micros / 1000)
if now > maxInteger - ttl then return 3 end
local expiry = now + ttl
-- Redis 7 ACL checks prevent predictable post-write failures. Permission checks
-- use the actual key and command shapes. An acquisition also needs release
-- permission for best-effort compensation and the ordinary lease lifecycle.
local function grantPermitted(flag)
    return redis.acl_check_cmd('ZADD', key, flag, decimal(expiry), member)
        and redis.acl_check_cmd('ZREVRANGE', key, '0', '0', 'WITHSCORES')
        and redis.acl_check_cmd('PEXPIREAT', key, decimal(expiry))
        and (op ~= 'acquire' or redis.acl_check_cmd('ZREM', key, member))
end
local previous
-- Never scan an unbounded foreign sorted set. The namespace must be reserved.
local count = redis.call('ZCARD', key)
if count > cap then return 3 end
if op == 'acquire' then
    if count > 0 and redis.call('ZSCORE', key, member) then return 4 end
    redis.call('ZREMRANGEBYSCORE', key, '-inf', decimal(now))
    count = redis.call('ZCARD', key)
    if count > 0 then
        local first = redis.call('ZRANGE', key, 0, 0)[1]
        if not validMember(first) then return 3 end
        if string.sub(member, 1, 1) == 'x' or string.sub(first, 1, 1) == 'x' then return 0 end
        if count >= cap then return 2 end
    end
    if not grantPermitted('NX') then return 5 end
    if redis.call('ZADD', key, 'NX', decimal(expiry), member) ~= 1 then return 4 end
else
    local raw = redis.call('ZSCORE', key, member)
    if not raw then return 0 end
    previous = integer(raw)
    if previous == nil then return 3 end
    if previous <= now then return 0 end
    if op == 'held' then return 1 end
    if op == 'release' then
        return redis.call('ZREM', key, member)
    end
    if not grantPermitted('XX') then return 5 end
    redis.call('ZADD', key, 'XX', decimal(expiry), member)
end
-- All confirmed owners must remain until their own deadlines. A release need
-- not shorten the key's lifetime; an acquire or renewal repairs its expiry.
-- Redis scripts do not roll back. If a post-write command fails, attempt to
-- undo only this acquisition or restore only this owner's previous score.
-- Even successful compensation does not turn the error into a confirmed result.
local last = redis.pcall('ZREVRANGE', key, 0, 0, 'WITHSCORES')
local latest = type(last) == 'table' and integer(last[2]) or nil
if latest ~= nil and latest >= expiry then
    if redis.pcall('PEXPIREAT', key, decimal(latest)) == 1 then return 1 end
end
if op == 'acquire' then
    redis.pcall('ZREM', key, member)
else
    redis.pcall('ZADD', key, 'XX', decimal(previous), member)
end
return redis.error_reply('LOCK cannot confirm lease expiry; compensation attempted')
