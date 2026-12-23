<?php
// Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz

use app\ws\ConnectionRegistry;
use app\ws\Deliverer;
use app\ws\StateCleaner;
use app\ws\WsRedis;
use PHPUnit\Framework\TestCase;

/**
 * 跨节点投递 / 原子队列 / 孤儿键清理 自检（需本机 Redis；无 redis 扩展或连不上时跳过）。
 */
final class WsClusterTest extends TestCase
{
    private array $keys = [];

    protected function setUp(): void
    {
        if (!$this->redisUp()) {
            $this->markTestSkipped('Redis 不可用，跳过集群一致性集成测试');
        }
        ConnectionRegistry::reset();
        ConnectionRegistry::setNodeId('');
    }

    protected function tearDown(): void
    {
        if ($this->keys !== []) {
            WsRedis::call(function ($r) {
                foreach ($this->keys as $key) {
                    $r->del($key);
                }
                return true;
            });
            $this->keys = [];
        }
        ConnectionRegistry::reset();
        ConnectionRegistry::setNodeId('');
    }

    private function redisUp(): bool
    {
        $pong = WsRedis::call(fn($r) => $r->ping());
        return $pong === true || $pong === '+PONG';
    }

    private function key(string $suffix): string
    {
        $key = 'test:wscluster:' . bin2hex(random_bytes(6)) . ':' . $suffix;
        $this->keys[] = $key;
        return $key;
    }

    public function testPopListAndTakeListAreAtomic(): void
    {
        $key = $this->key('list');
        WsRedis::call(function ($r) use ($key) {
            foreach (['a', 'b', 'c', 'd', 'e'] as $v) {
                $r->rPush($key, $v);
            }
            return true;
        });
        $this->assertSame(['a', 'b', 'c'], WsRedis::popList($key, 3));
        $this->assertSame(['d', 'e'], WsRedis::popList($key, 10));
        $this->assertSame([], WsRedis::popList($key, 10));

        $key2 = $this->key('take');
        WsRedis::call(function ($r) use ($key2) {
            $r->rPush($key2, 'x');
            $r->rPush($key2, 'y');
            return true;
        });
        $this->assertSame(['x', 'y'], WsRedis::takeList($key2));
        $this->assertSame([], WsRedis::takeList($key2));
    }

    public function testCrossNodeRoutingAndOfflineFallback(): void
    {
        $uid = random_int(700000000, 799999999);
        $remote = 'node-b-' . bin2hex(random_bytes(3));
        $this->keys[] = 'ws:user:' . $uid;
        $pushKey = 'ws:node:' . $remote . ':push';
        $this->keys[] = $pushKey;
        $offlineKey = 'im:offline:' . $uid;
        $this->keys[] = $offlineKey;

        ConnectionRegistry::setNodeId('node-a');
        WsRedis::call(fn($r) => $r->setex('ws:user:' . $uid, 30, $remote));
        Deliverer::pushToMember($uid, '{"type":"message"}', true);

        $queued = WsRedis::call(fn($r) => $r->lRange($pushKey, 0, -1)) ?? [];
        $this->assertCount(1, $queued);
        $msg = json_decode($queued[0], true);
        $this->assertSame($uid, $msg['uid']);
        $this->assertSame('{"type":"message"}', $msg['frame']);
        $this->assertTrue($msg['offline']);

        // 路由到本节点但本机无连接：不自我入队，按标记落离线队列
        WsRedis::call(fn($r) => $r->setex('ws:user:' . $uid, 30, 'node-a'));
        Deliverer::pushToMember($uid, '{"type":"recall"}', true);
        $this->assertCount(1, WsRedis::call(fn($r) => $r->lRange($pushKey, 0, -1)) ?? []);
        $this->assertSame(['{"type":"recall"}'], WsRedis::call(fn($r) => $r->lRange($offlineKey, 0, -1)) ?? []);

        // 登出踢线按 ws:user 索引路由到目标节点队列
        $kickKey = 'ws:node:' . $remote . ':kick';
        $this->keys[] = $kickKey;
        WsRedis::call(fn($r) => $r->setex('ws:user:' . $uid, 30, $remote));
        ConnectionRegistry::enqueueKick($uid, 'sid-1');
        $this->assertSame(["$uid:sid-1"], WsRedis::call(fn($r) => $r->lRange($kickKey, 0, -1)) ?? []);

        // 新连接落在本节点（node-a）且旧连接在 node-b：attach 向旧节点投递 wildcard 踢线
        $fd = random_int(10000, 99999);
        $this->keys[] = 'ws:conn:' . $fd;
        ConnectionRegistry::attach($fd, $uid, 'sid-2');
        $kicks = WsRedis::call(fn($r) => $r->lRange($kickKey, 0, -1)) ?? [];
        $this->assertContains("$uid:*", $kicks);
    }

    public function testStateCleanerRemovesOrphansAndKeepsActiveRooms(): void
    {
        $db = new \support\Db();
        $db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $db->setAsGlobal();
        $db->bootEloquent();
        $pdo = \support\Db::connection()->getPdo();
        $pdo->exec('CREATE TABLE live_rooms (id INTEGER PRIMARY KEY, status INTEGER NOT NULL DEFAULT 1)');
        $pdo->exec('CREATE TABLE voice_rooms (id INTEGER PRIMARY KEY, status INTEGER NOT NULL DEFAULT 1)');
        $pdo->exec('CREATE TABLE voice_room_members (room_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role INTEGER NOT NULL DEFAULT 0)');

        $closedLive = random_int(800000000, 809999999);
        $activeLive = random_int(810000000, 819999999);
        $closedVoice = random_int(820000000, 829999999);
        $activeVoice = random_int(830000000, 839999999);
        \support\Db::table('live_rooms')->insert([
            ['id' => $closedLive, 'status' => 0],
            ['id' => $activeLive, 'status' => 1],
        ]);
        \support\Db::table('voice_rooms')->insert([
            ['id' => $closedVoice, 'status' => 0],
            ['id' => $activeVoice, 'status' => 1],
        ]);
        \support\Db::table('voice_room_members')->insert([
            ['room_id' => $closedVoice, 'user_id' => 900001, 'role' => 1],
            ['room_id' => $activeVoice, 'user_id' => 900002, 'role' => 1],
        ]);

        $u1 = random_int(910000000, 919999999);
        $u2 = random_int(920000000, 929999999);
        $keys = [
            "live:room:$closedLive:online", "live:room:$closedLive:danmaku", "live:room:$closedLive:mic",
            "live:roomuser:$u1", "live:room:$activeLive:online", "live:roomuser:$u2",
            "im:room:$closedVoice:online", "im:roomuser:$u1", "im:room:$activeVoice:online", "im:roomuser:$u2",
            'ws:state:cleanup:lock',
        ];
        $this->keys = array_merge($this->keys, $keys);

        WsRedis::call(function ($r) use ($closedLive, $activeLive, $closedVoice, $activeVoice, $u1, $u2) {
            $r->sAdd("live:room:$closedLive:online", (string) $u1);
            $r->sAdd("live:roomuser:$u1", (string) $closedLive);
            $r->rPush("live:room:$closedLive:danmaku", '{"content":"x"}');
            $r->sAdd("live:room:$closedLive:mic", (string) $u1);
            $r->sAdd("live:room:$activeLive:online", (string) $u2);
            $r->sAdd("live:roomuser:$u2", (string) $activeLive);
            $r->sAdd("im:room:$closedVoice:online", (string) $u1);
            $r->sAdd("im:roomuser:$u1", (string) $closedVoice);
            $r->sAdd("im:room:$activeVoice:online", (string) $u2);
            $r->sAdd("im:roomuser:$u2", (string) $activeVoice);
            return true;
        });

        StateCleaner::run();

        $exists = fn(string $k) => (bool) WsRedis::call(fn($r) => $r->exists($k));
        $this->assertFalse($exists("live:room:$closedLive:online"));
        $this->assertFalse($exists("live:room:$closedLive:danmaku"));
        $this->assertFalse($exists("live:room:$closedLive:mic"));
        $this->assertFalse($exists("live:roomuser:$u1"));
        $this->assertTrue($exists("live:room:$activeLive:online"));
        $this->assertTrue($exists("live:roomuser:$u2"));
        $this->assertFalse($exists("im:room:$closedVoice:online"));
        $this->assertFalse($exists("im:roomuser:$u1"));
        $this->assertTrue($exists("im:room:$activeVoice:online"));
        $this->assertTrue($exists("im:roomuser:$u2"));
        $this->assertSame(0, \support\Db::table('voice_room_members')->where('room_id', $closedVoice)->count());
        $this->assertSame(1, \support\Db::table('voice_room_members')->where('room_id', $activeVoice)->count());
    }
}
