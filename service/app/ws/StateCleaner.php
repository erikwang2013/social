<?php
// Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
namespace app\ws;

use support\Db;

/**
 * 实时态孤儿键清理：关播/关房流程在 DB 更新后、Redis 删键前中断会留下残留键
 * （PHP/Rust 均是先改 status 再清 Redis，Rust 关房事务失败会在状态未改时保留现场）。
 * WS worker 每 30s 调 run()，Redis SETNX 选主保证多节点只跑一份；DB 为事实源，
 * 仅清理 status!=1 或不存在的房间的在线/弹幕/麦位/用户索引键（voice 另清残留成员行）。
 */
final class StateCleaner
{
    private const SCAN_COUNT = 200;
    private const MAX_BATCHES = 20; // 每轮最多扫 4000 键，避免阻塞 ws worker 事件循环
    private static array $cursors = [];

    public static function run(): void
    {
        $lock = WsRedis::call(fn($r) => $r->set('ws:state:cleanup:lock', '1', ['NX', 'EX' => 25]));
        if (!$lock) {
            return;
        }
        self::sweep('live:room:', 'live_rooms', 'live:roomuser:', false);
        self::sweep('im:room:', 'voice_rooms', 'im:roomuser:', true);
    }

    /** 扫描 {prefix}{id}:online，房间已关闭/不存在则清理实时态键 */
    public static function sweep(string $prefix, string $table, string $userPrefix, bool $voice): void
    {
        $found = self::scanOnlineKeys($prefix);
        if ($found === []) {
            return;
        }
        $ids = array_map('intval', array_keys($found));
        $status = [];
        foreach (Db::table($table)->whereIn('id', $ids)->pluck('status', 'id') as $id => $value) {
            $status[(int) $id] = (int) $value;
        }
        $closed = [];
        foreach ($ids as $id) {
            if (($status[$id] ?? 0) !== 1) {
                $closed[] = $id;
            }
        }
        if ($closed === []) {
            return;
        }
        if ($voice) {
            // 关房事务中断残留的成员行：房间已关闭后无业务意义
            Db::table('voice_room_members')->whereIn('room_id', $closed)->delete();
        }
        foreach ($closed as $id) {
            $onlineKey = $prefix . $id . ':online';
            $uids = WsRedis::call(fn($r) => $r->sMembers($onlineKey)) ?? [];
            foreach ($uids as $uid) {
                WsRedis::call(fn($r) => $r->sRem($userPrefix . $uid, $id));
            }
            WsRedis::call(function ($r) use ($prefix, $id) {
                $r->del($prefix . $id . ':online');
                $r->del($prefix . $id . ':danmaku');
                $r->del($prefix . $id . ':mic');
                return true;
            });
        }
    }

    /** SCAN {prefix}*:online；游标存进程内静态变量，下轮续扫，扫完重置 */
    private static function scanOnlineKeys(string $prefix): array
    {
        $pattern = $prefix . '*:online';
        $cursor = self::$cursors[$prefix] ?? null;
        return WsRedis::call(function ($r) use ($pattern, $prefix, &$cursor) {
            $found = [];
            $batches = 0;
            do {
                $keys = $r->scan($cursor, $pattern, self::SCAN_COUNT);
                if (!is_array($keys)) {
                    break;
                }
                foreach ($keys as $key) {
                    if (preg_match('/^' . preg_quote($prefix, '/') . '(\d+):online$/', (string) $key, $m)) {
                        $found[$m[1]] = (string) $key;
                    }
                }
                $batches++;
            } while ((int) $cursor > 0 && $batches < self::MAX_BATCHES);
            self::$cursors[$prefix] = (int) $cursor > 0 ? $cursor : null;
            return $found;
        }) ?? [];
    }
}
