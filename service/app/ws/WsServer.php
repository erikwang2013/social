<?php
// Copyright (c) 2026 erik <erik@erik.xyz> — https://erik.xyz
namespace app\ws;

use Workerman\Connection\TcpConnection;
use Workerman\Worker;
use app\common\JwtHelper;
use app\common\UserStatus;

/**
 * ws worker handler（webman process handler：实例方法由 worker_bind 绑到 Worker 回调）。
 * 握手鉴权（?token=JWT）→ 注册连接；消息转交 ActionHandler（Task 4）。
 */
class WsServer
{
    private static ?Worker $worker = null;
    private static bool $liveDrainStarted = false;
    private static int $lastMaintenance = 0;

    public function __construct(string $nodeId = '')
    {
        ConnectionRegistry::setNodeId($nodeId);
    }

    public function onWorkerStart(Worker $worker): void
    {
        self::$worker = $worker;
    }

    /** 节点定时器：仅子进程事件循环运行中注册才生效（webman 自定义进程 onWorkerStart 在 master 执行） */
    private static function ensureLiveDrain(): void
    {
        if (self::$liveDrainStarted) {
            return;
        }
        self::$liveDrainStarted = true;
        \Workerman\Timer::add(0.1, function () {
            self::drainLiveBroadcast();
            self::drainNodePush();
            self::drainNodeKick();
            if (time() - self::$lastMaintenance >= 30) {
                self::$lastMaintenance = time();
                ConnectionRegistry::refreshAll();
                StateCleaner::run();
            }
        });
    }

    /** 节点踢线队列：登出按 ws:user 索引路由到本节点，只踢同 sid 的本机连接，避免误踢新会话 */
    private static function drainNodeKick(): void
    {
        foreach (WsRedis::popList('ws:node:' . ConnectionRegistry::nodeId() . ':kick', 200) as $item) {
            [$uid, $sid] = array_pad(explode(':', (string) $item, 2), 2, '');
            $uid = (int) $uid;
            // sid='*' 为跨节点单连接策略的强制踢线（同 uid 新连接落在其他节点）
            if ($uid > 0 && ($sid === '*' || ConnectionRegistry::sidForUid($uid) === $sid)) {
                $fd = ConnectionRegistry::localFd($uid);
                if ($fd !== null) {
                    self::kick($fd);
                }
            }
        }
    }

    /** 其他节点/进程入队的定向推送：{uid, frame, offline} → 本机直推或离线落队 */
    private static function drainNodePush(): void
    {
        foreach (WsRedis::popList('ws:node:' . ConnectionRegistry::nodeId() . ':push', 200) as $raw) {
            $msg = json_decode((string) $raw, true);
            if (!is_array($msg) || !is_string($msg['frame'] ?? null)) {
                continue;
            }
            Deliverer::pushLocal((int) ($msg['uid'] ?? 0), $msg['frame'], (bool) ($msg['offline'] ?? false));
        }
    }

    /** Rust gRPC 入队的推送消息（{uid, frame}，uid 为目标用户）：按 uid 路由投递 */
    private static function drainLiveBroadcast(): void
    {
        foreach (WsRedis::popList('social:live:broadcast', 200) as $raw) {
            $msg = json_decode((string) $raw, true);
            if (!is_array($msg) || !is_string($msg['frame'] ?? null)) {
                continue;
            }
            $uid = (int) ($msg['uid'] ?? 0);
            if ($uid > 0) {
                Deliverer::pushToMember($uid, $msg['frame'], false);
            }
        }
    }

    public function onWebSocketConnect(TcpConnection $conn, \Workerman\Protocols\Http\Request $request): void
    {
        $payload = null;
        $token = (string) $request->get('token', '');
        if ($token !== '') {
            $payload = JwtHelper::decode($token);
        }
        $sid = (string) ($payload->sid ?? '');
        if (!$payload
            || ($payload->type ?? '') !== 'access'
            || JwtHelper::isRevoked($payload->jti)
            || ($sid !== '' && JwtHelper::isSidRevoked($sid))) {
            $conn->close();
            return;
        }
        $uid = (int) $payload->sub;
        if (!UserStatus::isActive($uid)) {
            $conn->close();
            return;
        }
        $sid = (string) ($payload->sid ?? '');
        $oldFd = ConnectionRegistry::attach($conn->id, $uid, $sid);
        if ($oldFd !== null) {
            self::kick($oldFd);
        }
        $conn->send(Envelope::encode(Envelope::T_READY, ['uid' => $uid]));
        self::drainOffline($conn, $uid);
        self::ensureLiveDrain();
    }

    /** 连接就绪后冲刷离线队列（先 ready 后帧，客户端按序处理；原子取出防跨节点并发重复投递） */
    private static function drainOffline(TcpConnection $conn, int $uid): void
    {
        foreach (WsRedis::takeList('im:offline:' . $uid) as $frame) {
            $conn->send((string) $frame);
        }
    }

    public function onMessage(TcpConnection $conn, string $data): void
    {
        $uid = ConnectionRegistry::uidFor($conn->id);
        if ($uid === null) {
            $conn->close();
            return;
        }
        $env = Envelope::decode($data);
        if ($env === null) {
            $conn->send(Envelope::encode(Envelope::T_ERROR, ['msg' => 'invalid frame']));
            return;
        }
        ActionHandler::handle($conn->id, $uid, $env);
    }

    public function onClose(TcpConnection $conn): void
    {
        $uid = ConnectionRegistry::uidFor($conn->id);
        ConnectionRegistry::detach($conn->id);
        if ($uid !== null) {
            static $cc = null;
            $cc ??= new \app\call\CallCenter();
            $cc->onDisconnect($uid);
            static $rc = null;
            $rc ??= new \app\room\RoomCenter();
            $rc->onDisconnect($uid);
            static $lc = null;
            $lc ??= new \app\live\LiveCenter();
            $lc->onDisconnect($uid);
        }
    }

    /** 推帧给本机 fd（仅本 worker 的 connections 可达） */
    public static function sendToFd(int $fd, string $frame): void
    {
        $conn = self::$worker?->connections[$fd] ?? null;
        if ($conn !== null) {
            $conn->send($frame);
        }
    }

    private static function kick(int $fd): void
    {
        self::sendToFd($fd, Envelope::encode(Envelope::T_KICKED));
        $conn = self::$worker?->connections[$fd] ?? null;
        if ($conn !== null) {
            $conn->close();
        }
    }
}
