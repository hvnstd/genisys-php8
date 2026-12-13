<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Java Edition 主线程接口(SourceInterface):
 * 由 Network::processInterfaces() 每 tick 驱动 process(),从 JavaNetServer
 * 线程队列取连接事件,委托 JavaSession 状态机处理。
 *
 */

namespace pocketmine\network\java;

use pocketmine\network\Network;
use pocketmine\network\protocol\DataPacket;
use pocketmine\network\SourceInterface;
use pocketmine\Player;
use pocketmine\Server;

class JavaInterface implements SourceInterface{

	/** @var Server */
	private $server;
	/** @var Network */
	private $network;
	/** @var JavaNetServer */
	private $thread;
	/** @var JavaSession[] */
	private $sessions = [];
	/** @var Player[] */
	private $players = []; //sessionId => Player,阶段3 play 就绪后创建
	/** @var int[] */
	private $identifiers = []; //spl_object_id(Player) => sessionId
	/** @var bool */
	private $shutdown = false;

	public function __construct(Server $server, int $port, string $interface = "0.0.0.0"){
		$this->server = $server;
		$this->thread = new JavaNetServer($server->getLogger(), $server->getLoader(), $port, $interface);
	}

	public function setNetwork(Network $network){
		$this->network = $network;
	}

	/**
	 * @return bool
	 */
	public function process(){
		$work = false;
		JavaChunkCache::sweepStalePending(); //waiter 超时不依赖下一次新请求才触发
		if(!$this->shutdown and extension_loaded("pmmpthread") and $this->thread->isTerminated()){
			//bind/listen 失败线程直接终止:不能静默无 Java 监听照常运行
			$this->shutdown = true;
			$this->server->getLogger()->critical("[Java] network thread terminated (bind/listen failed?), Java Edition clients cannot connect");
		}
		if(method_exists($this->thread, "step")){
			try{
				$this->thread->step(); //shim:主线程非阻塞轮询
			}catch(\Throwable $e){
				$this->server->getLogger()->error("[Java] network step failed: " . $e->getMessage());
				$this->server->getLogger()->logException($e);
			}
		}
		//每 tick 事件上限:连接/字节洪泛时队列无界排空会饿死主线程,剩余留到下一 tick
		$events = 0;
		while($events < 500 and ($str = $this->thread->readThreadToMainPacket()) !== null){
			++$events;
			$work = true;
			$str = (string)$str;
			try{
				$this->handleEvent($str);
			}catch(\Throwable $e){
				//单会话异常只断该会话,不能冒泡到 Network::processInterfaces
				//触发 emergencyShutdown 注销整个 Java 接口、陪葬全部会话。
				$this->server->getLogger()->error("[Java] session event failed: " . $e->getMessage());
				$this->server->getLogger()->logException($e);
				$parts = explode(" ", $str, 3);
				if(isset($parts[1]) and is_numeric($parts[1])){
					$this->forceCloseSession((int)$parts[1], "internal error");
				}
			}
		}
		//tick 中会话可能自关闭并从注册表移除,遍历副本避免边改边走
		foreach(array_values($this->sessions) as $session){
			try{
				$session->tick();
			}catch(\Throwable $e){
				$this->server->getLogger()->error("[Java] session tick failed for {$session->getUsername()}: " . $e->getMessage());
				$this->server->getLogger()->logException($e);
				$this->forceCloseSession($session->getSessionId(), "internal error");
			}
		}
		return $work;
	}

	/**
	 * 异常路径强制关闭单个会话:先走 JavaSession::close() 保存窗口/玩家数据/
	 * 注销 ChunkLoader,再断 TCP;close 本身再抛错也不能拖垮接口。
	 */
	private function forceCloseSession(int $sessionId, string $reason){
		try{
			$this->closeSession($sessionId, $reason);
		}catch(\Throwable $e){
			$this->server->getLogger()->error("[Java] force close session $sessionId failed: " . $e->getMessage());
			unset($this->sessions[$sessionId], $this->players[$sessionId]);
		}
		try{
			$this->dropConnection($sessionId);
		}catch(\Throwable $e){
		}
	}

	private function handleEvent(string $str){
		$parts = explode(" ", $str, 4);
		switch($parts[0]){
			/** @noinspection PhpMissingBreakStatementInspection */
			case "O":
				$this->sessions[(int)$parts[1]] = new JavaSession($this, (int)$parts[1], $parts[2], (int)$parts[3]);
				break;
			case "R":
				$sessionId = (int)$parts[1];
				if(isset($this->sessions[$sessionId])){
					$this->sessions[$sessionId]->receive(base64_decode(isset($parts[2]) ? $parts[2] : ""));
				}
				break;
			case "D":
				$sid = (int)$parts[1];
				$name = isset($this->sessions[$sid]) ? $this->sessions[$sid]->getUsername() : "?";
				$state = isset($this->sessions[$sid]) ? $this->sessions[$sid]->getState() : -1;
				$this->server->getLogger()->warning("[Java][socket-close] session=$sid user=" . ($name ?? "?") . " state=$state (客户端主动断开 TCP)");
				$this->closeSession($sid, "connection closed");
				break;
		}
	}

	public function writePackets(int $sessionId, string $bytes){
		$this->thread->pushMainToThreadPacket("S $sessionId " . base64_encode($bytes));
	}

	/**
	 * 会话结束的唯一入口(含 Player 摘除),幂等:
	 * 未关闭的会话先委托 JavaSession::close() 做窗口写回/玩家数据保存/
	 * ChunkLoader 注销;close() 末尾会回调本方法,第二次进入时会话已标记
	 * closed,才真正从注册表摘除,避免递归与重复广播。
	 */
	public function closeSession($sessionId, $reason = "unknown reason"){
		$sessionId = (int)$sessionId;
		if(!isset($this->sessions[$sessionId])){
			return;
		}
		$session = $this->sessions[$sessionId];
		if(!$session->isClosed()){
			$session->close();
			return;
		}
		//先摘注册表再广播/关 Player,防回调重入时重复处理
		unset($this->sessions[$sessionId]);
		$session->despawnFromPe(); //PE 侧下线广播(内部幂等)
		$this->onJavaLeave($session);
		if(isset($this->players[$sessionId])){
			$player = $this->players[$sessionId];
			unset($this->identifiers[spl_object_id($player)]);
			unset($this->players[$sessionId]);
			$player->close($player->getLeaveMessage(), $reason);
		}
		//必须关 TCP:旧路径只注销会话不发 C,被踢客户端不关 socket 时
		//每 59 秒发 1 字节即可永久占用连接槽位(D 事件路径发 C 无害,线程侧 isset 守卫)
		$this->dropConnection($sessionId);
	}

	/** 同名并发登录踢旧会话,防双会话各持一份背包复制/覆盖 */
	public function kickDuplicateUsername(JavaSession $new){
		foreach(array_values($this->sessions) as $other){
			if($other !== $new and !$other->isClosed()
				and $other->getUsername() !== null and $other->getUsername() !== ""
				and strcasecmp($other->getUsername(), (string)$new->getUsername()) === 0){
				$this->forceCloseSession($other->getSessionId(), "duplicate login");
			}
		}
	}

	/**
	 * 通知线程关闭 TCP 连接(不发协议包)
	 */
	public function dropConnection(int $sessionId){
		$this->thread->pushMainToThreadPacket("C $sessionId");
	}

	/**
	 * JavaSession 进入 PLAY 状态后回调:发送 spawn 序列
	 */
	public function onPlayReady(JavaSession $session){
		$session->startGame();
		//Java 玩家互相可见:同维度双向补发列表+实体;跨维度只补玩家列表
		//(tab 列表全服可见,实体只在同维度渲染,防末地玩家出现在主世界)
		foreach($this->sessions as $other){
			if($other === $session or $other->getState() !== JavaSession::STATE_PLAY){
				continue;
			}
			$sameLevel = $other->getLevel() === $session->getLevel();
			$other->spawnJavaPlayer($session, true, $sameLevel);
			$session->spawnJavaPlayer($other, true, $sameLevel);
		}
	}

	/**
	 * 按 Java 实体 id 找会话
	 */
	/** 按用户名找在线 Java 会话(命令按名目标用);exact=false 时前缀匹配 */
	public function getSessionByName(string $name, bool $exact = false) : ?JavaSession{
		$name = strtolower($name);
		$found = null;
		foreach($this->sessions as $session){
			if($session->getState() !== JavaSession::STATE_PLAY or $session->getUsername() === null){
				continue;
			}
			$username = strtolower($session->getUsername());
			if($username === $name){
				return $session;
			}
			if(!$exact and strpos($username, $name) === 0){
				if($found !== null){
					return null; //前缀歧义,与 Server::getPlayer 一致不猜
				}
				$found = $session;
			}
		}
		return $found;
	}

	/** @return JavaSession[] 全部在线 Java 会话 */
	public function getSessions() : array{
		$out = [];
		foreach($this->sessions as $session){
			if($session->getState() === JavaSession::STATE_PLAY){
				$out[] = $session;
			}
		}
		return $out;
	}

	public function getSessionByEntityId(int $entityId) : ?JavaSession{
		foreach($this->sessions as $session){
			if($session->getState() === JavaSession::STATE_PLAY && $session->getEntityId() === $entityId){
				return $session;
			}
		}
		return null;
	}

	/**
	 * 广播 Java 玩家移动给其他 Java 会话
	 */
	public function broadcastJavaMove(JavaSession $from){
		foreach($this->sessions as $session){
			if($session !== $from and $session->getState() === JavaSession::STATE_PLAY
				and $session->getLevel() === $from->getLevel()){ //跨维度不广播移动/动画/装备/姿态
				$session->onJavaMove($from);
			}
		}
	}

	/**
	 * 广播 Java 玩家挥臂动画
	 */
	public function broadcastJavaAnimation(JavaSession $from){
		foreach($this->sessions as $session){
			if($session !== $from and $session->getState() === JavaSession::STATE_PLAY
				and $session->getLevel() === $from->getLevel()){ //跨维度不广播移动/动画/装备/姿态
				$session->sendJavaAnimation($from);
			}
		}
	}

	/** 广播 Java 玩家装备(主手/副手/盔甲)给其他 Java 会话 */
	public function broadcastJavaEquipment(JavaSession $from){
		foreach($this->sessions as $session){
			if($session !== $from and $session->getState() === JavaSession::STATE_PLAY
				and $session->getLevel() === $from->getLevel()){ //跨维度不广播移动/动画/装备/姿态
				$session->sendEquipmentOf($from);
			}
		}
	}

	/** 广播 Java 玩家举盾/拉弓等 hand-active 状态给其他 Java 会话 */
	public function broadcastJavaHandActive(JavaSession $from){
		foreach($this->sessions as $session){
			if($session !== $from and $session->getState() === JavaSession::STATE_PLAY
				and $session->getLevel() === $from->getLevel()){ //跨维度不广播移动/动画/装备/姿态
				$session->sendHandActiveOf($from);
			}
		}
	}

	/**
	 * Java 玩家离开:广播销毁 + 玩家列表移除
	 */
	public function onJavaLeave(JavaSession $session){
		foreach($this->sessions as $other){
			if($other !== $session and $other->getState() === JavaSession::STATE_PLAY){
				$other->despawnJavaPlayer($session);
			}
		}
	}

	/**
	 * PE 玩家上线时补发所有 Java 玩家的列表与实体(该玩家此前错过广播)
	 */
	public function syncToPlayer(\pocketmine\Player $player){
		if(!$player->isOnline()){
			return;
		}
		foreach($this->sessions as $session){
			if($session->getState() === JavaSession::STATE_PLAY){
				$session->spawnToPePlayer($player);
			}
		}
	}

	/**
	 * PE 玩家攻击/交互 Java 虚拟玩家(来自 Player INTERACT_PACKET hook)
	 */
	public function onPeInteract(\pocketmine\Player $attacker, int $peEntityId, int $action){
		foreach($this->sessions as $session){
			if($session->getPeEntityId() === $peEntityId){
				$session->onPeAttack($attacker);
				return;
			}
		}
	}

	/**
	 * PE 玩家上线:通知所有 Java 会话(实体+列表)
	 */
	public function onPeJoin(\pocketmine\Player $player){
		foreach($this->sessions as $session){
			if($session->getState() === JavaSession::STATE_PLAY){
				//列表全服,实体只发同维度会话
				$session->sendNamedEntity($player, true, $session->getLevel() === $player->getLevel());
			}
		}
	}

	/**
	 * PE 玩家下线:从所有 Java 会话移除
	 */
	public function onPeLeave(\pocketmine\Player $player){
		foreach($this->sessions as $session){
			if($session->getState() === JavaSession::STATE_PLAY){
				$session->despawnNamedEntity($player);
			}
		}
	}

	/**
	 * 当前 PLAY 状态的 Java 会话数(status MOTD 计数用)
	 */
	public function getPlaySessionCount() : int{
		$count = 0;
		foreach($this->sessions as $session){
			if($session->getState() === JavaSession::STATE_PLAY){
				++$count;
			}
		}
		return $count;
	}

	/**
	 * 把一条聊天/广播文本发给所有 PLAY 状态的 Java 会话
	 */
	public function broadcastChat($text){
		//TranslationContainer 需要翻译成实际文本再发给 Java 客户端
		if($text instanceof \pocketmine\event\TranslationContainer){
			$text = Server::getInstance()->getLanguage()->translateString($text->getText(), $text->getParameters());
		}else{
			$text = (string)$text;
		}
		foreach($this->sessions as $session){
			if($session->getState() === JavaSession::STATE_PLAY){
				$session->sendSystemChat($text);
			}
		}
	}

	/**
	 * 静态转发入口(Server::broadcastMessage 调用,含 PE 聊天/服务器广播)
	 */
	public static function forwardChat($message){
		//保持类型原样,由 broadcastChat 负责翻译/转换
		$server = Server::getInstance();
		if($server === null){
			return;
		}
		foreach($server->getInterfaces() as $interface){
			if($interface instanceof JavaInterface){
				$interface->broadcastChat($message);
			}
		}
	}

	/**
	 * PE 实体药水效果 → Java(Entity::addEffect/removeEffect 挂钩)
	 * PE 0.14 效果 id 与 Java 1.19.2 一致,直接透传
	 *
	 * @param \pocketmine\entity\Entity $entity
	 * @param \pocketmine\entity\Effect|null $effect null 表示移除
	 */
	public static function onPeEffect($entity, $effect, bool $removed = false, int $removedId = 0){
		$server = Server::getInstance();
		if($server === null){
			return;
		}
		$eid = $entity->getId();
		foreach($server->getInterfaces() as $interface){
			if(!($interface instanceof JavaInterface)){
				continue;
			}
			foreach($interface->sessions as $session){
				if($session->getState() !== JavaSession::STATE_PLAY
					or $session->getLevel() !== $entity->getLevel()){ //跨维度实体效果不透传
					continue;
				}
				if($removed){
					$session->sendPeEffectRemove($eid, $removedId);
				}elseif($effect !== null){
					$session->sendPeEffect($eid, $effect->getId(), $effect->getAmplifier(), $effect->getDuration());
				}
			}
		}
	}

	/**
	 * 天气变化 → 全部 Java 会话(game_state_change)
	 */
	public static function broadcastWeather(bool $raining, $level = null){
		$server = Server::getInstance();
		if($server === null){
			return;
		}
		foreach($server->getInterfaces() as $interface){
			if(!($interface instanceof JavaInterface)){
				continue;
			}
			foreach($interface->sessions as $session){
				//天气只发同维度会话(末地/下界不下主世界的雨)
				if($session->getState() === JavaSession::STATE_PLAY
					and ($level === null or $session->getLevel() === $level)){
					$session->sendWeather($raining);
				}
			}
		}
	}

	/**
	 * PE 实体死亡(Entity::kill 挂钩)→ Java 端倒地动画后销毁
	 */
	public static function onPeDeath(int $eid, $level = null){
		$server = Server::getInstance();
		if($server === null){
			return;
		}
		foreach($server->getInterfaces() as $interface){
			if(!($interface instanceof JavaInterface)){
				continue;
			}
			foreach($interface->sessions as $session){
				if($session->getState() === JavaSession::STATE_PLAY
					and ($level === null or $session->getLevel() === $level)){
					$session->onPeEntityDeath($eid);
				}
			}
		}
	}

	/**
	 * PE 爆炸 → 全部 Java 会话(Explosion::explode 挂钩):视觉 + 按距离伤害
	 */
	public static function onPeExplosion(float $x, float $y, float $z, float $radius, $level = null){
		$server = Server::getInstance();
		if($server === null){
			return;
		}
		foreach($server->getInterfaces() as $interface){
			if(!($interface instanceof JavaInterface)){
				continue;
			}
			foreach($interface->sessions as $session){
				//爆炸只影响同维度会话:主世界 TNT 不得炸末地/下界的 Java 玩家
				if($session->getState() === JavaSession::STATE_PLAY
					and ($level === null or $session->getLevel() === $level)){
					$session->onExplosion($x, $y, $z, $radius);
				}
			}
		}
	}

	public function putPacket(Player $player, DataPacket $packet, $needACK = false, $immediate = true){
		//阶段3 实现:PE DataPacket → Java 协议翻译
		return null;
	}

	public function close(Player $player, $reason = "unknown reason"){
		if(isset($this->identifiers[$h = spl_object_id($player)])){
			$sessionId = $this->identifiers[$h];
			//同样走统一关闭路径保存窗口/玩家数据,不能直接摘注册表丢弃会话
			$this->forceCloseSession($sessionId, $reason);
		}
	}

	public function setName($name){
		//Java status 响应实时构建,无预置 name
	}

	public function shutdown(){
		if(!$this->shutdown){
			$this->shutdown = true;
			//停服/紧急停服前先逐个保存会话(窗口写回+玩家数据落盘),再关网络线程
			foreach(array_keys($this->sessions) as $sessionId){
				$this->forceCloseSession((int)$sessionId, "server shutdown");
			}
			$this->thread->pushMainToThreadPacket("Q");
			$this->thread->quit();
		}
	}

	public function emergencyShutdown(){
		$this->shutdown();
	}

	/**
	 * @return Server
	 */
	public function getServer(){
		return $this->server;
	}
}
