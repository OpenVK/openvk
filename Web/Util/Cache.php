<?php

declare(strict_types=1);

namespace openvk\Web\Util;

use Predis\Client as RedisClient;
use Throwable;

/**
 * Tiny Redis-backed cache for expensive read-only computations.
 * Uses the same Redis endpoint as the rest of OpenVK (openvk.credentials.redis),
 * falling back to Chandler's redisUrl, and silently degrades to a plain call
 * when Redis is not configured or unreachable.
 */
class Cache
{
    private const PREFIX = "openvk:cache:";

    private static \Redis|RedisClient|null $redis = null;
    private static bool $initialized = false;

    private static function redis(): \Redis|RedisClient|null
    {
        if (self::$initialized) {
            return self::$redis;
        }

        self::$initialized = true;

        try {
            $redisConf    = OPENVK_ROOT_CONF["openvk"]["credentials"]["redis"] ?? null;
            $redisEnabled = !empty($redisConf) && !empty($redisConf["addr"]) && ($redisConf["enable"] ?? true);

            $host     = null;
            $port     = 6379;
            $password = null;
            $db       = null;
            $url      = null;

            if ($redisEnabled) {
                $host     = (string) $redisConf["addr"];
                $port     = (int) ($redisConf["port"] ?? 6379);
                $password = !empty($redisConf["password"]) ? (string) $redisConf["password"] : null;
            } elseif (!empty(CHANDLER_ROOT_CONF["redisUrl"])) {
                // Chandler-compatible configuration (cron state, signals)
                $url = (string) CHANDLER_ROOT_CONF["redisUrl"];
                $parts = parse_url($url);
                if (is_array($parts) && ($parts["scheme"] ?? "") === "tcp" && !empty($parts["host"])) {
                    $host     = $parts["host"];
                    $port     = (int) ($parts["port"] ?? 6379);
                    $password = isset($parts["pass"]) && $parts["pass"] !== "" ? $parts["pass"] : null;
                    if (!empty($parts["path"])) {
                        $trimmedDb = ltrim($parts["path"], "/");
                        if (ctype_digit($trimmedDb)) {
                            $db = (int) $trimmedDb;
                        }
                    }
                }
            } else {
                return null;
            }

            if ($host !== null && class_exists(\Redis::class)) {
                $client = new \Redis();
                if ($client->pconnect($host, $port, 0.5)) {
                    if ($password !== null) {
                        $client->auth($password);
                    }
                    if ($db !== null) {
                        $client->select($db);
                    }
                    self::$redis = $client;
                    return self::$redis;
                }
            }

            if (!class_exists(RedisClient::class)) {
                return null;
            }

            if ($redisEnabled) {
                self::$redis = new RedisClient([
                    'scheme'   => 'tcp',
                    'host'     => $host,
                    'port'     => $port,
                    'password' => $password,
                    'timeout'  => 0.5,
                ]);
            } else {
                self::$redis = new RedisClient($url, ['timeout' => 0.5]);
            }
        } catch (Throwable $e) {
            self::$redis = null;
        }

        return self::$redis;
    }

    public static function remember(string $key, int $ttl, callable $callback): mixed
    {
        $redis = self::redis();
        if (!$redis) {
            return $callback();
        }

        try {
            $cached = $redis->get(self::PREFIX . $key);
            if ($cached !== null && $cached !== false) {
                $decoded = json_decode($cached, true);
                if ($decoded !== null) {
                    return $decoded;
                }
            }
        } catch (Throwable $e) {
            return $callback();
        }

        $value = $callback();

        try {
            $redis->setex(self::PREFIX . $key, $ttl, json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (Throwable $e) {
            // caching is best-effort
        }

        return $value;
    }

    public static function forget(string $key): void
    {
        $redis = self::redis();
        if (!$redis) {
            return;
        }

        try {
            $redis->del(self::PREFIX . $key);
        } catch (Throwable $e) {
            // best-effort
        }
    }

    public static function forgetPattern(string $pattern): void
    {
        $redis = self::redis();
        if (!$redis) {
            return;
        }

        try {
            $prefix = self::PREFIX . $pattern;
            if ($redis instanceof \Redis) {
                $iterator = null;
                do {
                    $keys = $redis->scan($iterator, $prefix, 100);
                    if (is_array($keys) && !empty($keys)) {
                        try {
                            $redis->unlink($keys);
                        } catch (Throwable $e) {
                            $redis->del($keys);
                        }
                    }
                } while ($keys !== false && $iterator > 0);
            } else {
                $iterator = null;
                while (($res = $redis->scan($iterator, ['MATCH' => $prefix, 'COUNT' => 100])) !== false) {
                    if (is_array($res) && count($res) === 2 && is_array($res[1])) {
                        [$iterator, $keys] = $res;
                    } else {
                        $keys = is_array($res) ? $res : [];
                    }

                    if (!empty($keys)) {
                        try {
                            $redis->unlink($keys);
                        } catch (Throwable $e) {
                            $redis->del($keys);
                        }
                    }

                    if ($iterator === 0 || $iterator === '0' || $iterator === null) {
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            // best-effort
        }
    }
}
