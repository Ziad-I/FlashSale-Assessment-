local available_key = KEYS[1]
local hold_key = KEYS[2]
local expiry_zset_key = KEYS[3]

local qty = tonumber(ARGV[1])
local hold_id = tostring(ARGV[2])
local product_id = tostring(ARGV[3])
local created_at = tostring(ARGV[4])
local expires_at = tonumber(ARGV[5])

-- Check if available key exists
local current_stock = tonumber(redis.call('get', available_key))

if not current_stock or current_stock == false then
    return -2 -- Key missing, need hydration
end

if current_stock < qty then
    return -1 -- Insufficient stock
end

-- Perform operations
redis.call('decrby', available_key, qty)
redis.call('hset', hold_key, 'product_id', product_id, 'qty', qty, 'created_at', created_at, 'expires_at', expires_at, 'used', 0)
redis.call('zadd', expiry_zset_key, expires_at, hold_id)

return 1 -- Success
