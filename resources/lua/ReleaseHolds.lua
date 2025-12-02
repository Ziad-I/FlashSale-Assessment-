local expiry_zset_key = KEYS[1]
local current_time = tonumber(ARGV[1])
local limit = tonumber(ARGV[2])
local prefix = tostring(ARGV[3] or "")

-- Get expired holds (score <= current_time)
local expired_holds = redis.call('zrangebyscore', expiry_zset_key, '-inf', current_time, 'LIMIT', 0, limit)

if #expired_holds == 0 then
    return 0
end

local released_count = 0

for _, hold_id in ipairs(expired_holds) do
    local hold_key = prefix .. "hold:" .. tostring(hold_id)

    -- Check if hold exists
    local product_id = redis.call('hget', hold_key, 'product_id')
    local qty = tonumber(redis.call('hget', hold_key, 'qty'))
    local used = redis.call('hget', hold_key, 'used')


    -- Only release if data exists and it wasn't used (converted to order)
    if product_id and qty and used == '0' then
        local available_key = prefix .. "product:" .. product_id .. ":available"

        -- Atomically return stock
        -- We only increment if the key exists to avoid resurrecting dead products
        if redis.call('exists', available_key) == 1 then
            redis.call('incrby', available_key, qty)
        end

        released_count = released_count + 1
    end

    -- Cleanup: Delete hold key and remove from sorted set
    redis.call('del', hold_key)
    redis.call('zrem', expiry_zset_key, hold_id)
end

return released_count
