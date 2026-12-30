local t = redis.call('TIME')
local now = t[1] * 1000000 + t[2]
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now - 3600000000)
redis.call('ZADD', KEYS[1], now, ARGV[1])
redis.call('ZREMRANGEBYRANK', KEYS[1], 0, -1002)
redis.call('EXPIRE', KEYS[1], 3600)
if redis.call('ZCARD', KEYS[1]) <= 1000 then return 0 end
-- The next attempt also counts. Wait until only 999 prior events remain:
-- the second oldest of the 1001 retained events must expire.
local cutoff = redis.call('ZRANGE', KEYS[1], 1, 1, 'WITHSCORES')
return math.ceil((tonumber(cutoff[2]) + 3600000000 - now) / 1000000)
