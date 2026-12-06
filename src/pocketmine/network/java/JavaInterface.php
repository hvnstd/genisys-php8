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
		if(method_exists($this->thread, "step")){
			$this->thread->step(); //shim:主线程非阻塞轮询
		}
		while(($str = $this->thread->readThreadToMainPacket()) !== null){
			$work = true;
			$this->handleEvent((string)$str);
		}
		foreach($this->sessions as $session){
			$session->tick();
		}
		return $work;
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
	 * 会话主动结束(含 Player 摘除)
	 */
	public function closeSession($sessionId, $reason = "unknown reason"){
		$sessionId = (int)$sessionId;
		if(isset($this->sessions[$sessionId])){
			$this->sessions[$sessionId]->despawnFromPe(); //PE 侧下线广播
			$this->onJavaLeave($this->sessions[$sessionId]);
			if(isset($this->players[$sessionId])){
				$player = $this->players[$sessionId];
				unset($this->identifiers[spl_object_id($player)]);
				unset($this->players[$sessionId]);
				$player->close($player->getLeaveMessage(), $reason);
			}
			unset($this->sessions[$sessionId]);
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
		//Java 玩家互相可见:双向补发玩家列表 + 实体
		foreach($this->sessions as $other){
			if($other === $session or $other->getState() !== JavaSession::STATE_PLAY){
				continue;
			}
			$other->spawnJavaPlayer($session, true);
			$session->spawnJavaPlayer($other, true);
		}
	}

	/**
	 * 按 Java 实体 id 找会话
	 */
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
			if($session !== $from and $session->getState() === JavaSession::STATE_PLAY){
				$session->onJavaMove($from);
			}
		}
	}

	/**
	 * 广播 Java 玩家挥臂动画
	 */
	public function broadcastJavaAnimation(JavaSession $from){
		foreach($this->sessions as $session){
			if($session !== $from and $session->getState() === JavaSession::STATE_PLAY){
				$session->sendJavaAnimation($from);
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
				$session->sendNamedEntity($player, true);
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
				if($session->getState() !== JavaSession::STATE_PLAY){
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
	public function broadcastWeather(bool $raining){
		foreach($this->sessions as $session){
			if($session->getState() === JavaSession::STATE_PLAY){
				$session->sendWeather($raining);
			}
		}
	}

	/**
	 * PE 实体死亡(Entity::kill 挂钩)→ Java 端倒地动画后销毁
	 */
	public static function onPeDeath(int $eid){
		$server = Server::getInstance();
		if($server === null){
			return;
		}
		foreach($server->getInterfaces() as $interface){
			if(!($interface instanceof JavaInterface)){
				continue;
			}
			foreach($interface->sessions as $session){
				if($session->getState() === JavaSession::STATE_PLAY){
					$session->onPeEntityDeath($eid);
				}
			}
		}
	}

	/**
	 * PE 爆炸 → 全部 Java 会话(Explosion::explode 挂钩):视觉 + 按距离伤害
	 */
	public static function onPeExplosion(float $x, float $y, float $z, float $radius){
		$server = Server::getInstance();
		if($server === null){
			return;
		}
		foreach($server->getInterfaces() as $interface){
			if(!($interface instanceof JavaInterface)){
				continue;
			}
			foreach($interface->sessions as $session){
				if($session->getState() === JavaSession::STATE_PLAY){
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
			unset($this->identifiers[$h]);
			if(isset($this->players[$sessionId])){
				unset($this->players[$sessionId]);
			}
			if(isset($this->sessions[$sessionId])){
				unset($this->sessions[$sessionId]);
			}
			$this->dropConnection($sessionId);
		}
	}

	public function setName($name){
		//Java status 响应实时构建,无预置 name
	}

	public function shutdown(){
		if(!$this->shutdown){
			$this->shutdown = true;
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
