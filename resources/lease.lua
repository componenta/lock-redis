#!lua
-- Redis 7+: one sorted set per key. Member is a unique mode-tagged owner ID;
-- score is its absolute expiry in integer milliseconds. Return codes:
-- 0 contention/lost, 1 success, 2 capacity, 3 invalid input/state (no grant),
-- 4 duplicate owner identity (possibly an unconfirmed earlier acquisition).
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
    if redis.call('ZADD', key, 'NX', decimal(expiry), member) ~= 1 then return 4 end
else
    local raw = redis.call('ZSCORE', key, member)
    if not raw then return 0 end
    local previous = integer(raw)
    if previous == nil then return 3 end
    if previous <= now then return 0 end
    if op == 'held' then return 1 end
    if op == 'release' then
        return redis.call('ZREM', key, member)
    end
    redis.call('ZADD', key, 'XX', decimal(expiry), member)
end
-- All confirmed owners must remain until their own deadlines. A release need
-- not shorten the key's lifetime; an acquire or renewal repairs its expiry.
-- An error after ZADD is not rollback: the caller treats it as indeterminate.
local last = redis.call('ZREVRANGE', key, 0, 0, 'WITHSCORES')
local latest = integer(last[2])
if latest == nil or latest < expiry then return redis.error_reply('LOCK invalid maximum expiry') end
if redis.call('PEXPIREAT', key, decimal(latest)) ~= 1 then return redis.error_reply('LOCK cannot set expiry') end
return 1
