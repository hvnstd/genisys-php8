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
 * Java Edition 会话状态机(主线程侧):握手 → status / login → play。
 * status/login 完整;play 阶段实现 spawn 序列(Join Game/区块/位置)与
 * KeepAlive/移动/挖放方块的接收骨架(阶段4接入 Player)。
 *
 * 包 ID(play, protocol 760 / 1.19.2):取自 protocol.json packet mapper 的显式映射
 * (packet-ids.json 生成;types 键序与 ID 无关,不可用键序推导):
 *   C←S: join_game=0x25 difficulty=0x0b abilities=0x31 player_info=0x37
 *        position=0x39 update_view_position=0x4b spawn_position=0x4d
 *        map_chunk=0x21 keep_alive=0x20 system_chat=0x62 block_change=0x09
 *        update_time=0x5c update_health=0x55 kick_disconnect=0x19
 *   C→S: teleport_confirm=0x00 chat_command=0x04 chat_message=0x05 settings=0x08
 *        arm_animation=0x2f entity_action=0x1e tab_complete=0x09 update_sign=0x2e
 *        select_trade=0x26 set_beacon_effect=0x27 recipe_book=0x21 pick_item=0x1a
 *        set_creative_slot=0x2b block_dig=0x1d block_place=0x31 ...
 *        position=0x14 position_look=0x15 look=0x16 flying=0x17
 *        block_dig=0x1d block_place=0x31
 */

namespace pocketmine\network\java;

use pocketmine\Server;
use pocketmine\form\CustomForm;
use pocketmine\form\Form;
use pocketmine\form\ModalForm;
use pocketmine\form\SimpleForm;
use pocketmine\entity\Entity;
use pocketmine\item\Item;
use pocketmine\level\ChunkLoader;
use pocketmine\level\format\FullChunk;
use pocketmine\level\Level;
use pocketmine\math\Vector3;
use pocketmine\network\protocol\AddPlayerPacket;
use pocketmine\network\protocol\MovePlayerPacket;
use pocketmine\network\protocol\RemovePlayerPacket;
use pocketmine\utils\UUID;

class JavaSession implements ChunkLoader{

	const STATE_HANDSHAKING = 0;
	const STATE_STATUS = 1;
	const STATE_LOGIN = 2;
	const STATE_PLAY = 3;

	const PROTOCOL_VERSION = 760; //1.19.2,锁死

	/** 客户端视距(区块),Login 与 update_view_distance 必须一致 */
	const CLIENT_VIEW_DISTANCE = 2;

	const SPAWN_CHUNK_RADIUS = 1; //出生点 5x5 区块:原版客户端需要中心周围有实体地形才退出"加载地形"

	/** @var JavaInterface */
	private $interface;
	/** @var int */
	private $sessionId;
	/** @var string */
	private $ip;
	/** @var int */
	private $port;
	/** @var int */
	private $state = self::STATE_HANDSHAKING;
	/** @var int */
	private $protocolVersion = 0;
	/** @var JavaFrameDecoder */
	private $decoder;
	/** @var int */
	private $compressionThreshold = JavaFraming::NO_COMPRESSION;
	/** @var string|null */
	private $username = null;
	/** @var array 待答表单(可点击聊天降级) formId => [form,expires,step,values] */
	private $pendingForms = [];
	private $formIdCounter = 0;
	/** @var string */
	private $offlineUuid = "";
	/** @var bool */
	private $closed = false;
	/** @var bool */
	private $spawned = false;
	/** @var int */
	private $entityId = 1;
	/** @var float[] */
	private $position = [0.0, 128.0, 0.0];
	/** @var float */
	private $yaw = 0.0;
	/** @var float */
	private $pitch = 0.0;
	/** @var int */
	private $lastKeepAliveSent = 0;
	/** @var bool keep_alive 已发未回 */
	private $keepAlivePending = false;
	/** @var int */
	private $lastKeepAlivePayload = 0;
	/** @var float Java 侧血量 */
	private $javaHealth = 20.0;
	/** @var int 饥饿值 0-20 */
	private $food = 20;
	/** @var float 饱和度 */
	private $saturation = 5.0;
	/** @var bool 死亡状态(等待客户端 respawn) */
	private $dead = false;
	/** @var int 上次饥饿结算(毫秒) */
	private $lastHungerTick = 0;
	/** @var int 上次饥饿伤害(毫秒) */
	private $lastStarveDamage = 0;
	/** @var float|null 下落起点 y */
	private $fallStartY = null;
	/** @var bool 上一帧 onGround */
	private $lastOnGround = true;
	/** @var int PE 侧虚拟实体 ID */
	private $peEntityId = 0;
	/** @var array[] 物品栏:36-44 为快捷栏;元素 [itemId, count] 或 null */
	private $inventory = [];
	/** @var int 当前手持快捷栏位 0-8 */
	private $heldSlot = 0;
	/** @var float 举盾开始时刻(microtime),0=未举盾 */
	private $blockingSince = 0.0;
	/** @var int 举盾手 0=主手 1=副手 */
	private $blockingHand = 0;
	/** @var float 盾牌被斧破盾的冷却结束时刻 */
	private $shieldCooldownUntil = 0.0;
	/** @var float 蓄力开始时刻(弓/弩/三叉戟),0=未蓄力 */
	private $useStartTime = 0.0;
	/** @var int 蓄力手 0=主手 1=副手 */
	private $useHand = 0;
	/** @var string 蓄力物品名 bow|crossbow|trident */
	private $useItemName = "";
	/** @var bool 世界 join/spawn 包序列发完后才允许 tickWorld 补区块 */
	private $worldReady = false;
	/** @var array 已发送区块 "x,z" => true(真实)/1(空占位) */
	private $sentChunks = [];
	/** @var int[]|null 上次 tickWorld 区块扫描的中心 [cx,cz];中心未变且视野内已全发真实区块时跳过重扫 */
	private $chunkScanCenter = null;
	/** @var bool 上次扫描后视野半径内是否已全部发送真实区块 */
	private $chunkScanComplete = false;
	/** @var \pocketmine\level\Level|null 当前所在世界(null=主世界) */
	private $currentLevel = null;
	/** @var float 上次维度传送时刻(防传送门连跳) */
	private $lastDimensionSwitch = 0.0;
	/** @var array 区块异步序列化请求序号 "x,z" => int,防旧结果覆盖新内容 */
	private $chunkRequestSeq = [];
	/** @var float[] 出生点(x,y,z) */
	private $spawnPoint = [128.5, 64.0, 128.5];
	/** @var int|null ChunkLoader id;构造时由 Level::generateChunkLoaderId 分配(其内部调 getLoaderId 判空,故 getter 不可回调它) */
	public $loaderId = null;
	/** @var int 自身改块时置位,避免 onBlockChanged 回环 */
	private $blockSyncLock = 0;
	/** @var string[] 客户端注册的 custom_payload 通道 */
	private $registeredChannels = [];
	private $registeredChannelSet = [];
	/** @var bool 客户端是否为 YSM/OpenYSM 客户端 */
	private $ysmClient = false;
	/** @var string 客户端 YSM 版本号 */
	private $ysmVersion = "";
	/** @var int 当前窗口:0=玩家背包,1=工作台 */
	private $windowId = 0;
	/** @var int 窗口状态号(每次变更 +1,客户端据此丢弃过期更新) */
	private $windowStateId = 0;
	/** @var array 合成网格(3x3;玩家 2x2 只用前 4 格),元素 [itemId,count] 或 null */
	private $craftGrid = [];
	/** @var int[]|null 当前合成结果 */
	private $craftResult = null;
	/** @var int[]|null 鼠标携带物品 [itemId,count] */
	private $carriedItem = null;
	/** @var array 熔炉状态 posKey => [input,fuel,output,burn,maxBurn,cook] */
	private $furnaces = [];
	/** @var string|null 当前打开的熔炉坐标 key */
	private $furnacePos = null;
	/** @var int 熔炉窗口刷新分频计数器 */
	private $furnaceUpdateTick = 0;
	/** @var int 时间包发送分频计数器 */
	private $timeUpdateTick = 0;
	/** @var array Java 玩家位置缓存 sessionId => [x,y,z,yaw,pitch] */
	private $javaPlayerPos = [];
	/** @var array 世界掉落物 eid => [x,y,z,itemId,count] */
	private $drops = [];
	/** @var int 掉落物实体 id 计数器 */
	private $nextDropEid = 0x200000;

	//---- ChunkLoader:注册已发送区块,防 Level 回收;onBlockChanged 提供 PE→Java 方块同步 ----

	public function getLoaderId(){
		return $this->loaderId ?? 0;
	}

	public function isLoaderActive(){
		return !$this->closed and $this->state === self::STATE_PLAY;
	}

	public function getPosition(){
		return new \pocketmine\level\Position($this->position[0], $this->position[1], $this->position[2], $this->getLevel());
	}

	public function getX(){
		return $this->position[0];
	}

	public function getZ(){
		return $this->position[2];
	}

	public function getLevel(){
		return $this->currentLevel ?? Server::getInstance()->getDefaultLevel();
	}

	/** 当前世界(末地切换后为 endLevel) */
	private function level(){
		return $this->getLevel();
	}

	private function dimensionName() : string{
		$level = $this->getLevel();
		if($level !== null and $level->getDimension() === \pocketmine\level\Level::DIMENSION_END){
			return "minecraft:the_end";
		}
		if($level !== null and $level->getDimension() === \pocketmine\level\Level::DIMENSION_NETHER){
			return "minecraft:the_nether";
		}
		return "minecraft:overworld";
	}

	/** dimension_type 注册序 id(与 JavaCodec 注册表一致) */
	private function dimensionTypeId() : int{
		switch($this->dimensionName()){
			case "minecraft:the_end": return 1;
			case "minecraft:the_nether": return 2;
			default: return 0;
		}
	}

	public function isDead() : bool{
		return $this->dead;
	}

	/** 同维度 PE 观察者(实体广播只发给他们;玩家列表仍全服) */
	private function peObservers() : array{
		$out = [];
		foreach(Server::getInstance()->getOnlinePlayers() as $player){
			if($player->getLevel() === $this->getLevel()){
				$out[] = $player;
			}
		}
		return $out;
	}

	//---- 命令面 API:供 JavaCommandSender 适配内置命令的自目标/按名目标 ----

	public function getCommandSender() : JavaCommandSender{
		if($this->commandSender === null){
			$this->commandSender = new JavaCommandSender($this);
		}
		return $this->commandSender;
	}

	public function getYaw() : float{
		return $this->yaw;
	}

	public function getPitch() : float{
		return $this->pitch;
	}

	public function getY() : float{
		return $this->position[1];
	}

	public function isOnline() : bool{
		return !$this->closed and $this->state === self::STATE_PLAY;
	}

	public function getGamemode() : int{
		return $this->gamemode;
	}

	/** 与 PE Player::setGamemode 同语义:无效/未变化返回 false */
	public function setGamemode(int $gm) : bool{
		if($gm < 0 or $gm > 2 or $this->gamemode === $gm){
			return false; //旁观(3)无 PE 对应玩法,不接受
		}
		$this->gamemode = $gm;
		$this->allowFlight = ($gm === 1);
		if($gm !== 1){
			$this->flying = false;
		}
		//game_state_change reason 3 = change gamemode,value 为新模式
		$body = new JavaBinaryStream();
		$body->writeByte(3);
		$body->writeFloat((float)$gm);
		$this->sendPacket(0x1d, $body->getBuffer());
		//abilities 同步(创造 allowFlying+creative)
		$p = new JavaBinaryStream();
		$p->writeByte($gm === 1 ? 0x0c : 0);
		$p->writeFloat(0.05);
		$p->writeFloat(0.1);
		$this->sendPacket(0x31, $p->getBuffer());
		$this->savePlayerData();
		return true;
	}

	/**
	 * 命令传送:$pos 为 Vector3/Position,或 Player/JavaCommandSender(取其位置)。
	 * 发 position 包拉客户端,tickWorld 按新位置补区块;PE/Java 观察者同步移动。
	 */
	public function teleport($pos, $yaw = null, $pitch = null) : bool{
		$targetLevel = null;
		if($pos instanceof \pocketmine\Player){
			$x = $pos->x; $y = $pos->y; $z = $pos->z;
			$yaw = $yaw ?? $pos->getYaw();
			$pitch = $pitch ?? $pos->getPitch();
			$targetLevel = $pos->getLevel();
		}elseif($pos instanceof JavaCommandSender){
			$sp = $pos->getSession()->getPosition();
			$x = $sp->x; $y = $sp->y; $z = $sp->z;
			$yaw = $yaw ?? $pos->getSession()->getYaw();
			$pitch = $pitch ?? $pos->getSession()->getPitch();
			$targetLevel = $pos->getSession()->getLevel();
		}elseif($pos instanceof Vector3){
			$x = $pos->x; $y = $pos->y; $z = $pos->z;
			if($pos instanceof \pocketmine\level\Position){
				$targetLevel = $pos->getLevel();
			}
		}else{
			return false;
		}
		$this->dismountPeEntity();
		//跨维度传送走 switchDimension(respawn 包换维度+清缓存+观察者
		//despawn/spawn),此前只改坐标,客户端维度/区块与服务端不一致
		if($targetLevel !== null and $targetLevel !== $this->getLevel()){
			if($yaw !== null){
				$this->yaw = (float)$yaw;
			}
			if($pitch !== null){
				$this->pitch = max(-90.0, min(90.0, (float)$pitch));
			}
			$default = Server::getInstance()->getDefaultLevel();
			$this->switchDimension($targetLevel === $default ? null : $targetLevel,
				[(float)$x, (float)$y, (float)$z]);
			return true;
		}
		$this->position = [(float)$x, (float)$y, (float)$z];
		if($yaw !== null){
			$this->yaw = (float)$yaw;
		}
		if($pitch !== null){
			$this->pitch = max(-90.0, min(90.0, (float)$pitch));
		}
		$this->fallStartY = null;
		$this->airborneSince = null;
		$this->moveBudget = 2.0;
		$this->upBudget = 1.6;
		$this->lastPositionTime = microtime(true);
		$this->lastPositionCorrection = 0.0;
		$this->sendPositionCorrection(); //强制位置包(节流已清零)
		$this->lastMoveBroadcast = 0.0;
		$this->broadcastPeMove();
		$this->interface->broadcastJavaMove($this);
		return true;
	}

	public function getHealth() : float{
		return $this->javaHealth;
	}

	/** 与 PE setHealth 同语义:<=0 死亡(不触发图腾,/kill 直达) */
	public function setHealth(float $health){
		if($this->dead){
			return;
		}
		$this->javaHealth = max(0.0, min(20.0, $health));
		$this->sendHealth();
		if($this->javaHealth <= 0.0){
			$this->die("死了");
		}
	}

	public function getFood() : int{
		return $this->food;
	}

	public function getExperience() : int{
		return $this->exp;
	}

	public function addExperience(int $n){
		$this->addExp($n);
	}

	/** XpCommand 的 L 后缀:本服 20 exp = 1 级 */
	public function addExpLevel($levels){
		$this->addExp((int)$levels * 20);
	}

	/** PE Item 入 Java 背包;无 Java 对应物返回 false(不蒸发,由调用方报错) */
	public function givePeItem(\pocketmine\item\Item $item) : bool{
		$slot = self::javaItemOf($item);
		if($slot === null){
			return false;
		}
		$slot[1] = max(1, $item->getCount()); //javaItemOf 钳 64,give 可超一组,addToInventory 按 64 拆
		$this->addToInventory($slot);
		return true;
	}

	/** 手持物品(PE 形态,供 /enchant);空手返回 air Item */
	public function getHeldPeItem() : \pocketmine\item\Item{
		$slot = $this->inventory[36 + $this->heldSlot] ?? null;
		return $slot === null ? \pocketmine\item\Item::get(0, 0, 0) : self::javaToPeItem($slot);
	}

	public function setHeldPeItem(\pocketmine\item\Item $item){
		$slot = self::javaItemOf($item);
		$this->inventory[36 + $this->heldSlot] = $slot;
		$this->sendInventory();
	}

	/**
	 * /clear 语义:清全部或指定物品,maxCount=0 只计数不清除。
	 * $peId/$peMeta 为 PE 物品 id/meta;返回实际清除(或计数)数量。
	 */
	public function clearInventory($peId = null, $peMeta = null, int $maxCount = -1) : int{
		$removed = 0;
		foreach($this->inventory as $i => $slot){
			if($slot === null){
				continue;
			}
			if($peId !== null){
				$pe = self::javaToPeItem($slot);
				if($pe->getId() !== (int)$peId or ($peMeta !== null and $pe->getDamage() !== (int)$peMeta)){
					continue;
				}
			}
			if($maxCount === 0){
				$removed += $slot[1];
				continue;
			}
			$take = $maxCount < 0 ? $slot[1] : min($slot[1], $maxCount - $removed);
			if($take <= 0){
				break;
			}
			$removed += $take;
			$slot[1] -= $take;
			$this->inventory[$i] = $slot[1] > 0 ? $slot : null;
			if($maxCount > 0 and $removed >= $maxCount){
				break;
			}
		}
		if($maxCount !== 0 and $removed > 0){
			$this->sendInventory();
		}
		return $removed;
	}

	/** 效果命令面:存储+发 entity_effect;瞬间治疗/伤害直接结算血量 */
	public function addCommandEffect(\pocketmine\entity\Effect $effect){
		$id = $effect->getId();
		if($id === \pocketmine\entity\Effect::HEALING){
			$this->setHealth($this->javaHealth + 4.0 * (1 << $effect->getAmplifier()));
			return;
		}
		if($id === \pocketmine\entity\Effect::HARMING){
			$this->damage(6.0 * (1 << $effect->getAmplifier()), "被魔法杀死了", "generic");
			return;
		}
		$this->commandEffects[$id] = [$effect->getAmplifier(), $this->tickCount + max(1, $effect->getDuration())];
		if($id === \pocketmine\entity\Effect::ABSORPTION){
			$this->absorptionHealth = max($this->absorptionHealth, 4.0 * ($effect->getAmplifier() + 1));
			$this->sendAbsorptionMetadata();
		}
		$this->sendPeEffect($this->entityId, $id, $effect->getAmplifier(), $effect->getDuration());
	}

	public function removeCommandEffect(int $id){
		unset($this->commandEffects[$id]);
		if($id === \pocketmine\entity\Effect::ABSORPTION){
			$this->absorptionHealth = 0.0;
			$this->sendAbsorptionMetadata();
		}
		$this->sendPeEffectRemove($this->entityId, $id);
	}

	/** 吸收心 metadata index 15(float)同步 */
	private function sendAbsorptionMetadata(){
		$m = new JavaBinaryStream();
		$m->writeVarInt($this->entityId);
		$m->writeVarInt(15);
		$m->writeVarInt(2); //type float
		$m->writeFloat($this->absorptionHealth);
		$m->writeByte(0xff);
		$this->sendPacket(0x50, $m->getBuffer()); //entity_metadata
	}

	/** 效果等级(未过期),无则 -1 */
	private function commandEffectAmplifier(int $id) : int{
		return $this->hasCommandEffect($id) ? (int)$this->commandEffects[$id][0] : -1;
	}

	/**
	 * commandEffects tick 结算:此前只存表+发包,再生/毒/凋零永不结算,
	 * 抗性/抗火/力量/虚弱不参与伤害,过期也不通知客户端。
	 * 间隔与 PE Effect::canTick 同公式(剩余时长 % 间隔 == 0 触发)。
	 */
	private function tickCommandEffects(){
		if($this->commandEffects === []){
			return;
		}
		foreach($this->commandEffects as $id => $e){
			$remaining = $e[1] - $this->tickCount;
			if($remaining <= 0){
				$this->removeCommandEffect($id); //过期通知+吸收池清零
				continue;
			}
			if($this->dead){
				continue;
			}
			$amp = max(0, (int)$e[0]);
			switch($id){
				case \pocketmine\entity\Effect::REGENERATION:
					$interval = max(1, 40 >> min($amp, 5));
					if($remaining % $interval === 0 and $this->javaHealth < 20.0){
						$this->javaHealth = min(20.0, $this->javaHealth + 1.0);
						$this->sendHealth();
					}
					break;
				case \pocketmine\entity\Effect::POISON:
					$interval = max(1, 25 >> min($amp, 4));
					if($remaining % $interval === 0 and $this->javaHealth > 1.0){
						$this->damage(1.0, "中毒死了", "poison"); //毒不致死(留 1 血)
					}
					break;
				case \pocketmine\entity\Effect::WITHER:
					$interval = max(1, 50 >> min($amp, 5));
					if($remaining % $interval === 0){
						$this->damage(1.0, "凋零死了", "wither"); //凋零可致死
					}
					break;
				//抗性/抗火在 damage() 结算,力量/虚弱在 computeJavaAttackDamage,
				//吸收血池在 damage() 先扣——此处只负责到期清理
			}
		}
	}

	/** @return \pocketmine\entity\Effect[] 未过期效果(克隆,防命令改表) */
	public function getCommandEffects() : array{
		$out = [];
		foreach($this->commandEffects as $id => $e){
			if($e[1] <= $this->tickCount){
				unset($this->commandEffects[$id]);
				continue;
			}
			$effect = \pocketmine\entity\Effect::getEffect($id);
			if($effect !== null){
				$effect = clone $effect;
				$effect->setAmplifier($e[0]);
				$effect->setDuration($e[1] - $this->tickCount);
				$out[$id] = $effect;
			}
		}
		return $out;
	}

	public function hasCommandEffect(int $id) : bool{
		return isset($this->commandEffects[$id]) and $this->commandEffects[$id][1] > $this->tickCount;
	}

	/** /spawnpoint/床:个人出生点带 level(持久化,respawn 优先用它) */
	public function setSpawnPoint(Vector3 $pos){
		$this->customSpawn = [(float)$pos->x, (float)$pos->y, (float)$pos->z];
		$level = ($pos instanceof \pocketmine\level\Position and $pos->getLevel() !== null)
			? $pos->getLevel() : $this->getLevel();
		$this->customSpawnLevel = $level !== null ? $level->getFolderName() : null;
		$this->spawnPoint = $this->customSpawn;
		$this->savePlayerData();
	}

	public function getSpawnLevelName() : ?string{
		return $this->customSpawnLevel;
	}

	public function getSpawnPoint() : array{
		return $this->customSpawn ?? $this->spawnPoint;
	}

	public function kick(string $reason = ""){
		$this->disconnect($reason === "" ? "Kicked by admin" : $reason);
	}

	public function onChunkChanged(FullChunk $chunk){
		if($this->closed or $this->state !== self::STATE_PLAY){
			return;
		}
		$cx = $chunk->getX();
		$cz = $chunk->getZ();
		if(!isset($this->sentChunks["$cx,$cz"])){
			return;
		}
		if($this->sentChunks["$cx,$cz"] === 1 and !$this->chunkHasTerrain($chunk)){
			return; //不要用真实区块的空状态覆盖临时占位
		}
		//大范围方块变化时重发整块,保持 Java 侧视图同步
		$this->sendChunk($cx, $cz, $chunk);
	}

	public function onChunkLoaded(FullChunk $chunk){
	}

	public function onChunkUnloaded(FullChunk $chunk){
	}

	public function onChunkPopulated(FullChunk $chunk){
	}

	public function onBlockChanged(Vector3 $block){
		//自己改的块已手动同步过,跳过(防回环)
		if($this->blockSyncLock > 0){
			--$this->blockSyncLock;
			return;
		}
		$level = $this->getLevel();
		if($level === null or $this->closed or $this->state !== self::STATE_PLAY){
			return;
		}
		$bx = $block->x; $by = $block->y; $bz = $block->z;
		if(!isset($this->sentChunks[((int)$bx >> 4) . "," . ((int)$bz >> 4)])){
			return; //Java 端未收到该区块时,不发孤立 block_change
		}
		$nb = self::makeLevelNeighborLookup($level, $bx, $by, $bz);
		$state = JavaBlockMap::toJava($level->getBlockIdAt($bx, $by, $bz), $level->getBlockDataAt($bx, $by, $bz), $nb);
		$body = new JavaBinaryStream();
		$body->writePosition($bx, $by, $bz);
		$body->writeVarInt($state);
		$this->sendPacket(0x09, $body->getBuffer()); //block_change
	}
	/** @var array PE 玩家实体同步状态 spl_object_id(player) => [x,y,z,yaw,eid] */
	private $pePlayers = [];
	/** @var int 经验(挖矿/击杀) */
	private $exp = 0;
	/** @var int[] PE 实体死亡流程 eid => 死亡时间戳(播放倒地动画后销毁) */
	private $peDeathTimes = [];
	/** @var array 待回弹按钮 [x,y,z,peId,restoreMeta,at] */
	private $pendingButtons = [];
	/** @var int|null 正在乘坐的 PE 实体 eid(船) */
	private $ridingEid = null;
	/** @var array 临时槽窗口(附魔台/铁砧):windowId => [槽 => item] */
	private $tempSlots = [];
	/** @var string|null 附魔台坐标 key(数书架用) */
	private $enchantPos = null;
	/** @var int 附魔种子(选项刷新时重掷,发给客户端 property 3) */
	private $enchantSeed = 0;
	/** @var int[] 三档等级需求(property 0-2);0 = 不可附魔 */
	private $enchantCosts = [0, 0, 0];
	/** @var array 三档附魔结果:option => [[peEnchId, lvl], ...]|null */
	private $enchantOffers = [null, null, null];
	/** @var string|null 上次生成 offers 时槽 0 物品签名,变化才重掷 */
	private $enchantOfferSig = null;
	/** @var int 乘坐同步节流 */
	private $rideTick = 0;
	/** @var string|null 酿造台 tile 坐标 key */
	private $brewPos = null;
	/** @var string|null 铁砧改名输入(name_item 包) */
	private $anvilName = null;
	/** @var int|null 当前交易村民 eid(windowId=7 merchant) */
	private $merchantEid = null;
	/** @var int 当前选中交易下标(offers 数组内位置) */
	private $selectedTrade = 0;
	/** @var bool 上次同步给 Java 的天气状态 */
	private $lastRainState = false;
	/** @var int 区块生成节流计数 */
	private $genTick = 0;
	/** @var float 上次虚空伤害时间(0.5s 节流) */
	private $lastVoidPull = 0.0;
	/** @var array PE 实体同步状态 spl_object_id(entity) => [Entity, x,y,z,yaw,pitch,eid] */
	private $peEntities = [];
	/** @var int */
	private $equipmentTick = 0;
	/** @var int[] spl_object_id(player) => 装备 hash */
	private $equipCache = [];
	/** @var array|null 箱子窗口:27 格 + PE tile 坐标 key */
	private $chestGrid = null;
	private $chestPos = null;
	private $chestIsShulker = false;
	/** @var array|null 开箱时快照(Java 槽位),关闭时逐格 diff 合并写回 */
	private $chestSnapshot = null;
	/** @var array|null 通用容器窗口(windowId=8:漏斗/发射器/投掷器/驴骡箱)格子 */
	private $genericGrid = null;
	private $genericSnapshot = null;
	/** @var string|null 通用容器 tile 坐标 key;实体存储时为 null */
	private $genericPos = null;
	/** @var int|null 通用容器实体 eid(驴/骡箱子) */
	private $genericEntityEid = null;
	/** @var int 通用容器格数 */
	private $genericSlots = 0;
	/** @var array|null 商人窗口(windowId=7)交易表与状态 */
	private $merchantTrades = null;
	private $merchantEntityEid = null;
	/** @var object|null 流浪商人实体引用(uses 持久化写回) */
	private $merchantEntity = null;
	/** @var float[] 挖掘开始时间 "x,y,z" => microtime(瞬挖校验) */
	private $digStarted = [];
	/** @var float 聊天/命令令牌桶 */
	private $chatTokens = 5.0;
	private $chatTokenTime = 0.0;
	private $merchantSelected = 0;
	/** @var float[] 载具输入 [sideways, forward](steer_vehicle) */
	private $vehicleInput = [0.0, 0.0];
	/** @var bool 载具跳跃键(steer_vehicle flags bit0) */
	private $vehicleJump = false;
	/** @var float 骑乘实体上次 vehicle_move 时间(速度钳制) */
	private $lastVehicleMove = 0.0;
	/** @var float 骑乘跳跃垂直速度(服务端模拟) */
	private $rideJumpVel = 0.0;
	/** @var array 拴绳:entityEid => sessionId(静态,跨会话可见归属) */
	private static $leashedBy = [];
	/** @var array|null 酿造台开窗快照(Java 槽位),同上 */
	private $brewSnapshot = null;
	/** @var int 游戏模式 0=生存 1=创造(持久化) */
	private $gamemode = 0;
	/** @var bool 客户端状态(此前为动态属性) */
	private $sneaking = false;
	private $sprinting = false;
	/** @var bool 鞘翅滑翔中(entity_action 8 触发,落地/入水/脱鞘翅清除) */
	private $gliding = false;
	/** @var float 烟花加速截止时间(microtime) */
	private $boostUntil = 0.0;
	/** @var int 滑翔耐久节流 tick */
	private $glideTick = 0;
	private $sleeping = false;
	private $allowFlight = false;
	private $onGround = true;
	/** @var float 上次成功攻击时间(攻击冷却计时,1.9+ 公式) */
	private $lastAttackTime = 0.0;
	/** @var bool 客户端 abilities 上报的飞行状态(仅 allowFlight/创造时可信) */
	private $flying = false;
	/** @var float 水平移动预算(令牌桶,格):按当前姿态速度上限随时间补充,防固定余量被高频包刷爆 */
	private $moveBudget = 2.0;
	/** @var float 向上移动预算(令牌桶,格):跳跃高度约 1.25,桶上限留余量 */
	private $upBudget = 1.6;
	/** @var float|null 离地时刻(空中合理性校验);null=在地面/水中/攀爬/飞行 */
	private $airborneSince = null;
	/** @var float 离地时脚部 y */
	private $airborneBaseY = 0.0;
	/** @var float 本次离地达到的最高 y */
	private $airborneMaxY = 0.0;
	/** @var bool 玩家数据已加载(防 startGame 重入覆盖) */
	private $playerDataLoaded = false;
	/** @var array|null 存档位置候选 [x,y,z],startGame 校验区块后采用 */
	private $savedPosition = null;
	/** @var int tick 计数(周期性保存玩家数据用) */
	private $tickCount = 0;
	/** @var float 上次接受位置包的时间(速度校验) */
	private $lastPositionTime = 0.0;
	/** @var float 上次发送位置纠正包的时间(防洪泛) */
	private $lastPositionCorrection = 0.0;
	/** @var array 命令面效果表 effectId => [amplifier, expireTick] */
	private $commandEffects = [];
	/** @var JavaCommandSender|null 命令发送者适配器(缓存,保 === 身份) */
	private $commandSender = null;
	/** @var float[]|null /spawnpoint 设置的个人出生点(持久化) */
	private $customSpawn = null;
	/** @var string|null 个人出生点所在 level 文件夹名(持久化 spawnLevel) */
	private $customSpawnLevel = null;
	/** @var string|null 存档所在 level 文件夹名(startGame 恢复维度用) */
	private $savedLevelName = null;
	/** @var float 吸收血池(图腾/金苹果/吸收效果):伤害先扣吸收 */
	private $absorptionHealth = 0.0;
	/** @var float 上次受击时刻(0.5s 无敌帧补差) */
	private $lastHurtTime = 0.0;
	/** @var float 上次受击最终伤害(补差基准) */
	private $lastHurtAmount = 0.0;
	/** @var int[] 容器占用锁:坐标 key => sessionId(Java 会话间互斥,PE 玩家不在此列) */
	private static $containerLocks = [];
	/** @var int[] 实体存储占用锁:eid => sessionId(驴/骡箱子,防双人快照覆盖/复制) */
	private static $entityStorageLocks = [];
	/** @var string|null 当前窗口原点方块坐标 key(距离/存活复查用);实体窗口为 null */
	private $windowOriginPos = null;
	/** @var int|null 当前窗口原点实体 eid(商人/驴骡箱);方块窗口为 null */
	private $windowOriginEid = null;
	/** @var int Java 酿造剩余 tick(窗口打开期间由 tickBrewing 推进) */
	private $brewTimeLeft = 0;
	/** @var int Java 酿造燃料余量(1 烈焰粉 = 20 次) */
	private $brewFuelCharges = 0;
	/** @var string|null 酿造进行中的原料/瓶子签名,变化则重置计时 */
	private $brewSig = null;
	/** @var int 熔炉写回 PE tile 的节流计数 */
	private $furnaceSaveTick = 0;
	/** @var float */
	private $lastMoveBroadcast = 0.0;
	/** @var int */
	private static $nextPeEntityId = 0x40000000;

	/**
	 * 虚拟皮肤(64x32 RGBA 纯青色),供 PE 客户端渲染 Java 玩家
	 */
	private static function peSkinData() : string{
		static $skin = null;
		if($skin === null){
			$skin = str_repeat("\x00\xc8\xff\xff", 8192 / 4);
		}
		return $skin;
	}

	private function peUuid() : UUID{
		return UUID::fromBinary(hex2bin($this->offlineUuid));
	}

	/**
	 * Java 玩家在 PE 侧可见:玩家列表 + 实体 + 加入广播
	 */
	private function spawnToPe(){
		if($this->peEntityId !== 0){
			return;
		}
		$this->peEntityId = self::$nextPeEntityId++;
		$server = Server::getInstance();
		$uuid = $this->peUuid();

		$server->updatePlayerListData($uuid, $this->peEntityId, $this->username, "Standard_Custom", self::peSkinData());

		$pk = new AddPlayerPacket();
		$pk->uuid = $uuid;
		$pk->username = $this->username;
		$pk->eid = $this->peEntityId;
		$pk->x = $this->position[0];
		$pk->y = $this->position[1];
		$pk->z = $this->position[2];
		$pk->speedX = 0;
		$pk->speedY = 0;
		$pk->speedZ = 0;
		$pk->yaw = $this->yaw;
		$pk->pitch = $this->pitch;
		$pk->item = Item::get(0, 0, 0);
		$pk->metadata = [
			Entity::DATA_FLAGS => [Entity::DATA_TYPE_BYTE, $this->pePoseFlags()],
			Entity::DATA_NAMETAG => [Entity::DATA_TYPE_STRING, $this->username],
			Entity::DATA_SHOW_NAMETAG => [Entity::DATA_TYPE_BYTE, 1],
		];
		//实体只发同维度 PE 玩家(列表已全服更新);跨维度者切过来时补发
		Server::broadcastPacket($this->peObservers(), $pk);

		$server->broadcastMessage("Java玩家 " . $this->username . " 加入了服务器");
	}

	/**
	 * 从 PE 侧移除并广播退出
	 */
	public function despawnFromPe(){
		if($this->peEntityId === 0){
			return;
		}
		$server = Server::getInstance();
		$uuid = $this->peUuid();

		$pk = new RemovePlayerPacket();
		$pk->eid = $this->peEntityId;
		$pk->clientId = $uuid;
		Server::broadcastPacket($server->getOnlinePlayers(), $pk);
		$server->removePlayerListData($uuid);

		$server->broadcastMessage("Java玩家 " . $this->username . " 退出了服务器");
		$this->peEntityId = 0;
	}

	/**
	 * 向单个 PE 玩家补发本 Java 玩家(列表+实体),供其上线时同步
	 */
	public function spawnToPePlayer(\pocketmine\Player $player){
		if($this->peEntityId === 0 or !$player->spawned){
			return;
		}
		$server = Server::getInstance();
		$uuid = $this->peUuid();
		$server->updatePlayerListData($uuid, $this->peEntityId, $this->username, "Standard_Custom", self::peSkinData(), [$player]);
		if($player->getLevel() !== $this->getLevel()){
			return; //跨维度只补列表,实体等同维度时再发
		}

		$pk = new AddPlayerPacket();
		$pk->uuid = $uuid;
		$pk->username = $this->username;
		$pk->eid = $this->peEntityId;
		$pk->x = $this->position[0];
		$pk->y = $this->position[1];
		$pk->z = $this->position[2];
		$pk->speedX = 0;
		$pk->speedY = 0;
		$pk->speedZ = 0;
		$pk->yaw = $this->yaw;
		$pk->pitch = $this->pitch;
		$pk->item = Item::get(0, 0, 0);
		$pk->metadata = [
			Entity::DATA_FLAGS => [Entity::DATA_TYPE_BYTE, $this->pePoseFlags()],
			Entity::DATA_NAMETAG => [Entity::DATA_TYPE_STRING, $this->username],
			Entity::DATA_SHOW_NAMETAG => [Entity::DATA_TYPE_BYTE, 1],
		];
		$player->dataPacket($pk);
	}

	/**
	 * PE 玩家攻击本 Java 玩家:扣血 + PE 侧受击动画 + Java 客户端血条同步
	 */
	public function onPeAttack(\pocketmine\Player $attacker){
		if($this->peEntityId === 0 or $this->dead){
			return;
		}
		//跨维度校验:虚拟实体不在 level 实体表,此前末地 PE 玩家能隔维度
		//打主世界 Java 玩家(只靠 eid 命中)。距离与 PE 原生攻击一致(8 格)。
		if($attacker->getLevel() !== $this->getLevel()){
			return;
		}
		$dx = $attacker->x - $this->position[0];
		$dy = $attacker->y - $this->position[1];
		$dz = $attacker->z - $this->position[2];
		if($dx * $dx + $dy * $dy + $dz * $dz > 64.0){
			return;
		}
		$held = $attacker->getInventory()->getItemInHand();
		static $table = [268 => 4, 283 => 4, 272 => 5, 267 => 6, 276 => 7, 1003 => 8,
			271 => 3, 286 => 3, 275 => 3, 258 => 5, 279 => 6, 1006 => 7, 1040 => 9];
		$amount = (float)($table[$held->getId()] ?? 1);
		//锋利/力量/虚弱与 PE 打 PE、Java 打人同数值
		$sharp = $held->getEnchantmentLevel(\pocketmine\item\enchantment\Enchantment::TYPE_WEAPON_SHARPNESS);
		if($sharp > 0){
			$amount += 0.5 + 0.5 * $sharp;
		}
		if($attacker->hasEffect(\pocketmine\entity\Effect::STRENGTH)){
			$amount += 3 * ($attacker->getEffect(\pocketmine\entity\Effect::STRENGTH)->getAmplifier() + 1);
		}
		if($attacker->hasEffect(\pocketmine\entity\Effect::WEAKNESS)){
			$amount -= 4 * ($attacker->getEffect(\pocketmine\entity\Effect::WEAKNESS)->getAmplifier() + 1);
		}
		$isAxe = in_array($held->getId(), [271, 286, 275, 258, 279, 1006], true);
		$this->damage(max(0.0, $amount), "被 " . $attacker->getName() . " 击杀了", "generic",
			[$attacker->x, $attacker->y, $attacker->z], $isAxe);
		$pk = new \pocketmine\network\protocol\EntityEventPacket();
		$pk->eid = $this->peEntityId;
		$pk->event = \pocketmine\network\protocol\EntityEventPacket::HURT_ANIMATION;
		Server::broadcastPacket($this->peObservers(), $pk);
	}

	/**
	 * 生存结算:饥饿/饱和度/饿死
	 */
	private function tickSurvival(){
		if(!$this->spawned or $this->dead){
			return;
		}
		$this->tickGlide();
		$this->tickEnvironment();
		$this->tickMonsterAI();
		$now = (int)(microtime(true) * 1000);
		if($this->lastHungerTick === 0){
			$this->lastHungerTick = $now;
			$this->lastStarveDamage = $now;
			return;
		}
		if($now - $this->lastHungerTick < 30000){
			return;
		}
		$this->lastHungerTick = $now;
		if($this->saturation > 0){
			$this->saturation = max(0.0, $this->saturation - 0.5);
		}elseif($this->food > 0){
			--$this->food;
		}
		//饱食度足够时自然回血
		if($this->food >= 18 and $this->javaHealth < 20.0){
			$this->javaHealth = min(20.0, $this->javaHealth + 1.0);
		}
		$this->sendHealth();
		if($this->food <= 0 and $now - $this->lastStarveDamage >= 4000){
			$this->lastStarveDamage = $now;
			$this->damage(1.0, "饿死了", "starve");
		}
	}

	/** @var int 环境检测节流 */
	private $envTick = 0;
	/** @var int 氧气(tick,300=15s) */
	private $air = 300;
	/** @var float[] 各种环境伤害的上次时间 */
	private $lastEnvDamage = [];
	/** @var array 怪物攻击冷却 spl_object_id(entity) => 时间戳 */
	private $mobAttackCd = [];
	/** @var array 苦力怕引信 spl_object_id(entity) => [首次接近时间, 爆炸位置] */
	private $creeperFuse = [];
	/** @var int 怪物 AI 节流 */
	private $mobTick = 0;
	/** @var array Boss 血条统一注册表 key => uuid hex(龙/凋灵/袭击/监守者多源) */
	private $bossBars = [];
	/** @var array 已显示血条上次发送的 [title, health01] key => [string,float],差量发送免每秒重发 */
	private $bossBarState = [];

	/**
	 * Java 玩家环境伤害:岩浆/火/仙人掌/溺水/窒息(PE 世界的方块对 Java 生效)
	 */
	private function tickEnvironment(){
		if(++$this->envTick % 10 !== 0){
			return;
		}
		$level = $this->level();
		if($level === null){
			return;
		}
		$bx = (int)floor($this->position[0]);
		$by = (int)floor($this->position[1]);
		$bz = (int)floor($this->position[2]);
		if($by < 0 or $by > 127){
			return;
		}
		$in = $level->getBlockIdAt($bx, $by, $bz);
		$feet = $by > 0 ? $level->getBlockIdAt($bx, $by - 1, $bz) : 0;
		$head = $by < 127 ? $level->getBlockIdAt($bx, $by + 1, $bz) : 0;
		$now = microtime(true);
		$hit = function(float $dmg, float $cd, string $key, string $reason, string $cause = "generic") use ($now){
			$last = $this->lastEnvDamage[$key] ?? 0;
			if($now - $last >= $cd){
				$this->lastEnvDamage[$key] = $now;
				$this->damage($dmg, $reason, $cause);
			}
		};
		//岩浆(身体/脚下):0.5s 4 点
		if($in === 10 or $in === 11 or $feet === 10 or $feet === 11){
			$hit(4.0, 0.5, "lava", "试图在岩浆里游泳", "fire");
		}
		//火方块:0.5s 1 点
		if($in === 51 or $feet === 51 or $head === 51){
			$hit(1.0, 0.5, "fire", "被烧死了", "fire");
		}
		//仙人掌(身体四周):0.5s 1 点
		$touchCactus = false;
		foreach([[1, 0], [-1, 0], [0, 1], [0, -1]] as $off){
			if($level->getBlockIdAt($bx + $off[0], $by, $bz + $off[1]) === 81){
				$touchCactus = true;
				break;
			}
		}
		if($touchCactus){
			$hit(1.0, 0.5, "cactus", "被戳死了");
		}
		//溺水:头部在水里消耗氧气
		if($head === 8 or $head === 9){
			if($this->air > 0){
				$this->air -= 10; //每 10 tick(0.5s)-10,300 tick 用尽 = 15s
			}
			if($this->air <= 0){
				$hit(2.0, 1.0, "drown", "淹死了");
			}
		}else{
			$this->air = 300;
		}
		//窒息:头部在不透明方块(与光照同一份透光表,树叶/作物/栅栏等不算窒息)
		if($by + 1 <= 127){
			$headOpaque = JavaBlockMap::peLightProps($head)[1];
			if($headOpaque === 1){
				$hit(1.0, 0.5, "suffocate", "在墙里窒息了");
			}
		}
	}

	/** Java 玩家是否穿任意金装备(猪灵中立判定) */
	private function wearsGoldJava() : bool{
		static $gold = ["golden_helmet" => true, "golden_chestplate" => true, "golden_leggings" => true, "golden_boots" => true];
		for($slot = 5; $slot <= 8; ++$slot){
			$item = $this->inventory[$slot] ?? null;
			if($item !== null and isset($gold[JavaBlockMap::itemIdToName($item[0]) ?? ""])){
				return true;
			}
		}
		return false;
	}

	/**
	 * Boss 血条统一实现(boss_bar 0x0a,集成裁决):多源 desired-set 同步。
	 * 来源:末地龙 / 64 格内凋灵(每只一条) / 袭击波次 / 监守者。
	 * key => [title, health01, color];不在 desired 里的已显示条目自动 remove。
	 */
	private function syncBossBars(array $desired){
		foreach($desired as $key => $src){
			$uuid = md5("genisys-boss-" . $key);
			if(!isset($this->bossBars[$key])){
				$this->bossBars[$key] = $uuid;
				$this->bossBarState[$key] = [$src[0], $src[1]];
				$b = new JavaBinaryStream();
				$b->writeUUID($uuid);
				$b->writeVarInt(0); //add
				$b->writeString(json_encode(["text" => $src[0]], JSON_UNESCAPED_UNICODE));
				$b->writeFloat($src[1]);
				$b->writeVarInt($src[2]); //color
				$b->writeVarInt(0); //division none
				$b->writeByte(0); //flags
				$this->sendPacket(0x0a, $b->getBuffer());
			}else{
				//差量:标题/血量未变不重发(旧实现每 20 tick 无条件发 update health+title 两包,
				//血条静止时纯浪费;客户端状态与全量重发一致)
				$last = $this->bossBarState[$key] ?? null;
				if($last === null or $last[1] !== $src[1]){
					$b = new JavaBinaryStream();
					$b->writeUUID($uuid);
					$b->writeVarInt(2); //update health
					$b->writeFloat($src[1]);
					$this->sendPacket(0x0a, $b->getBuffer());
				}
				if($last === null or $last[0] !== $src[0]){
					$b = new JavaBinaryStream();
					$b->writeUUID($uuid);
					$b->writeVarInt(3); //update title
					$b->writeString(json_encode(["text" => $src[0]], JSON_UNESCAPED_UNICODE));
					$this->sendPacket(0x0a, $b->getBuffer());
				}
				$this->bossBarState[$key] = [$src[0], $src[1]];
			}
		}
		foreach($this->bossBars as $key => $uuid){
			if(!isset($desired[$key])){
				unset($this->bossBars[$key], $this->bossBarState[$key]);
				$b = new JavaBinaryStream();
				$b->writeUUID($uuid);
				$b->writeVarInt(1); //remove
				$this->sendPacket(0x0a, $b->getBuffer());
			}
		}
	}

	private function tickBossBars(){
		$desired = [];
		$level = $this->level();
		$server = Server::getInstance();
		//末地龙
		if($level !== null and $server->endLevel !== null and $level === $server->endLevel){
			foreach($level->getEntities() as $e){
				if($e instanceof \pocketmine\entity\EnderDragon and $e->isAlive()){
					$desired["dragon"] = ["Ender Dragon", max(0.0, min(1.0, $e->getHealth() / 200.0)), 2];
					break;
				}
			}
		}
		//凋灵/监守者(64 格内)
		foreach($this->peEntities as $info){
			$entity = $info[0];
			if($entity->closed or !$entity->isAlive()){
				continue;
			}
			$isWither = $entity instanceof \pocketmine\entity\Wither;
			$isWarden = !$isWither and $entity instanceof \pocketmine\entity\Warden; //直判类,免逐实体查映射表
			if(!$isWither and !$isWarden){
				continue;
			}
			$ddx = $entity->x - $this->position[0];
			$ddy = $entity->y - $this->position[1];
			$ddz = $entity->z - $this->position[2];
			if($ddx * $ddx + $ddy * $ddy + $ddz * $ddz > 4096){ //64^2,平方比较免 sqrt
				continue;
			}
			$health = max(0.0, min(1.0, $entity->getHealth() / max(1, $entity->getMaxHealth())));
			if($isWither){
				$desired["wither-" . $entity->getId()] = ["Wither", $health, 5];
			}else{
				$desired["warden"] = ["监守者", $health, 1];
			}
		}
		//袭击波次
		if($level !== null){
			$raid = \pocketmine\entity\ai\RaidAI::raidNear($level, $this->position[0], $this->position[2]);
			if($raid !== null){
				$health = $raid[1] > 0 ? max(0.0, min(1.0, ($raid[1] - $raid[0] + ($raid[2] > 0 ? 0.5 : 0)) / $raid[1])) : 0;
				$desired["raid"] = ["袭击 第 " . max(1, $raid[0]) . " / " . $raid[1] . " 波", $health, 1];
			}
		}
		$this->syncBossBars($desired);
	}

	/**
	 * PE 怪物对 Java 玩家的敌意:近战咬/骷髅射箭/苦力怕爆炸
	 */
	private function tickMonsterAI(){
		if(++$this->mobTick % 20 !== 0){
			return;
		}
		$this->tickBossBars();
		$level = $this->level();
		if($level === null){
			return;
		}
		$px = $this->position[0];
		$py = $this->position[1];
		$pz = $this->position[2];
		$now = microtime(true);
		$wearsGold = null; //猪灵判定用,本轮只查一次装备
		foreach($this->peEntities as $info){
			$entity = $info[0];
			if($entity->closed){
				continue;
			}
			//全部敌意判定射程 <= 20 格(监守者音波上限):平方距离预筛,
			//远处实体免查映射表+sqrt;苦力怕走远仍需清引信
			$ddx = $entity->x - $px;
			$ddy = $entity->y - $py;
			$ddz = $entity->z - $pz;
			$distSq = $ddx * $ddx + $ddy * $ddy + $ddz * $ddz;
			$hid = spl_object_id($entity);
			if($distSq > 400){
				unset($this->creeperFuse[$hid]);
				continue;
			}
			$javaName = JavaEntityMap::nameForEntity($entity);
			$dist = sqrt($distSq);
			if($javaName === "creeper"){ //creeper:3 格内 1.5s 引信后爆炸
				if($dist < 3){
					if(!isset($this->creeperFuse[$hid])){
						$this->creeperFuse[$hid] = $now;
					}elseif($now - $this->creeperFuse[$hid] >= 1.5){
						unset($this->creeperFuse[$hid]);
						$ex = new \pocketmine\level\Explosion(new \pocketmine\level\Position($entity->x, $entity->y, $entity->z, $level), 3.0, $entity); //构造器要求 Position,传 Vector3 必 TypeError
						$ex->explode(); //内部挂钩 Java 爆炸同步
						$entity->close(); //苦力怕自爆消失
					}
				}else{
					unset($this->creeperFuse[$hid]);
				}
				continue;
			}
			static $melee = ["ender_dragon" => 10.0, "zombie" => 3.0, "spider" => 2.0, "zombified_piglin" => 3.0, "slime" => 2.0, "silverfish" => 1.0, "cave_spider" => 2.0, "zombie_villager" => 3.0, "witch" => 3.0, "enderman" => 4.0, "phantom" => 6.0, "drowned" => 3.0, "piglin_brute" => 8.0, "hoglin" => 6.0, "wither" => 12.0, "endermite" => 2.0, "polar_bear" => 6.0, "goat" => 2.0, "vindicator" => 13.0, "ravager" => 12.0, "vex" => 9.0, "warden" => 30.0]; //javaName => 伤害
			$piglinDamage = null;
			if($javaName === "piglin"){ //猪灵中立:穿金装备且未记仇不攻击(不改 static 表,多会话互不串扰)
				$angry = $entity instanceof \pocketmine\entity\Piglin and $now < $entity->angryUntil;
				if($wearsGold === null){
					$wearsGold = $this->wearsGoldJava();
				}
				if($angry or !$wearsGold){
					$piglinDamage = 5.0;
				}
			}
			//closed 实体的冷却表清理(spl_object_id 复用防错配)
			if($entity->closed){
				unset($this->mobAttackCd[$hid], $this->creeperFuse[$hid]);
				continue;
			}
			$meleeDamage = $piglinDamage ?? ($javaName !== null ? ($melee[$javaName] ?? null) : null);
			if($meleeDamage !== null and $dist < ($javaName === "ender_dragon" ? 6.0 : 2.0)){
				$cd = $this->mobAttackCd[$hid] ?? 0;
				if($now - $cd >= 1.0){
					$this->mobAttackCd[$hid] = $now;
					$this->damage($meleeDamage, "被怪物杀死了", "generic", [$entity->x, $entity->y, $entity->z]);
				}
				continue;
			}
			if($javaName === "skeleton" and $dist < 12){ //skeleton 射箭
				$cd = $this->mobAttackCd[$hid] ?? 0;
				if($now - $cd >= 2.0){
					$this->mobAttackCd[$hid] = $now;
					$this->damage(2.0, "被骷髅射死了", "projectile", [$entity->x, $entity->y, $entity->z]);
					//骷髅挥臂音效
					$this->playBlockSoundAt($entity->x, $entity->y, $entity->z, "minecraft:entity.skeleton.shoot");
				}
			}
			//袭击/守卫者远程(简化:瞬时命中,无投射物/光束渲染)
			static $ranged = ["pillager" => [16, 3.0, 4.0, "被掠夺者射死了"], "evoker" => [8, 3.0, 6.0, "被唤魔者尖牙刺死了"], "guardian" => [16, 3.0, 6.0, "被守卫者激光射死了"], "elder_guardian" => [16, 3.0, 8.0, "被远古守卫者激光射死了"], "warden" => [20, 3.0, 10.0, "被监守者音波震死了"]];
			if($javaName !== null and isset($ranged[$javaName])){
				[$range, $interval, $dmg, $reason] = $ranged[$javaName];
				$inRange = $javaName === "warden" ? ($dist >= 8 and $dist <= $range) : $dist <= $range;
				$cd = $this->mobAttackCd[$hid] ?? 0;
				if($inRange and $now - $cd >= $interval){
					$this->mobAttackCd[$hid] = $now;
					$this->damage($dmg, $reason, $javaName === "pillager" ? "projectile" : "magic");
				}
			}
		}
	}


	/**
	 * 任意位置音效(named_sound_effect)
	 */
	private function playBlockSoundAt(float $x, float $y, float $z, string $name){
		$b = new JavaBinaryStream();
		$b->writeString($name);
		$b->writeVarInt(0);
		$b->writeInt(((int)floor($x)) * 8); //Effect Position = block pos * 8
		$b->writeInt(((int)floor($y)) * 8);
		$b->writeInt(((int)floor($z)) * 8);
		$b->writeFloat(1.0);
		$b->writeFloat(1.0);
		$this->sendPacket(0x17, $b->getBuffer()); //named_sound_effect
	}

	/**
	 * 爆炸(Explosion 挂钩):explode 包 + 按距离伤害
	 */
	public function onExplosion(float $x, float $y, float $z, float $radius){
		$b = new JavaBinaryStream();
		$b->writeFloat($x);
		$b->writeFloat($y);
		$b->writeFloat($z);
		$b->writeFloat($radius);
		$b->writeVarInt(0); //affectedBlockOffsets:客户端自己按破坏方块渲染,这里省略
		$b->writeFloat(0);
		$b->writeFloat(0);
		$b->writeFloat(0);
		$this->sendPacket(0x1b, $b->getBuffer()); //explosion
		$dist = sqrt(($x - $this->position[0]) ** 2 + ($y - $this->position[1]) ** 2 + ($z - $this->position[2]) ** 2);
		$reach = $radius * 2;
		if($dist < $reach){
			$dmg = max(1.0, round($radius * 7 * (1 - $dist / $reach)));
			$this->damage($dmg, "被炸死了", "explosion", [$x, $y, $z]);
		}
	}

	/**
	 * Java 玩家右键 PE 交互方块:门/活板门/栅栏门/拉杆/按钮(直接翻 PE meta,PE 红石自己响应)
	 */
	private function interactPeBlock(int $x, int $y, int $z, int $targetId){
		$level = $this->level();
		if($level === null or $y < 0 or $y > 127){
			return;
		}
		$meta = $level->getBlockDataAt($x, $y, $z);
		$flip = 0;
		$sound = null;
		switch($targetId){
			case 64: case 71: case 193: case 194: case 195: case 196: case 197: //门:翻下半的开位
				$dy = ($meta & 8) !== 0 ? -1 : 0; //点在上半 → 改下半
				$downMeta = $dy === -1 ? $level->getBlockDataAt($x, $y - 1, $z) : $meta;
				$level->setBlock(new \pocketmine\math\Vector3($x, $y + $dy, $z), \pocketmine\block\Block::get($targetId, $downMeta ^ 0x04), false, true);
				$sound = ($downMeta & 0x04) === 0 ? "minecraft:block.wooden_door.open" : "minecraft:block.wooden_door.close";
				return;
			case 96: case 167: //活板门(0.14 meta:0x04=open,0x08=top)
				$flip = 0x04;
				$sound = ($meta & 0x04) === 0 ? "minecraft:block.wooden_trapdoor.open" : "minecraft:block.wooden_trapdoor.close";
				break;
			case 107: case 183: case 184: case 185: case 186: case 187: //栅栏门
				$flip = 0x04;
				$sound = ($meta & 0x04) === 0 ? "minecraft:block.fence_gate.open" : "minecraft:block.fence_gate.close";
				break;
			case 69: //拉杆
				$flip = 0x08;
				$sound = "minecraft:block.lever.click";
				break;
			case 77: case 143: //按钮:1 秒后自动回弹
				$flip = 0x08;
				$sound = $targetId === 77 ? "minecraft:block.stone_button.click" : "minecraft:block.wooden_button.click";
				break;
			default:
				return;
		}
		$level->setBlock(new \pocketmine\math\Vector3($x, $y, $z), \pocketmine\block\Block::get($targetId, $meta ^ $flip), false, true);
		if($sound !== null){
			$this->playBlockSoundAt($x + 0.5, $y + 0.5, $z + 0.5, $sound);
		}
		//驱动 PE 红石(拉杆/按钮的 activate/deactivate 会通知邻居红石元件)
		try{
			$peBlock = $level->getBlock(new \pocketmine\math\Vector3($x, $y, $z));
			if($peBlock instanceof \pocketmine\block\Lever){
				if($peBlock->isActivated()){
					$peBlock->activate();
				}else{
					$peBlock->deactivate();
				}
			}elseif($peBlock instanceof \pocketmine\block\StoneButton){
				if($peBlock->isActivated()){
					$peBlock->activate();
					$level->scheduleUpdate($peBlock, 40); //PE 侧定时(0.14 StoneButton 无 onUpdate,实际回弹由下方 pendingButtons 完成)
				}
			}
		}catch(\Throwable $e){
		}
		if($targetId === 77 or $targetId === 143){
			$this->pendingButtons[] = [$x, $y, $z, $targetId, $meta, microtime(true) + 1.0];
		}
	}

	/**
	 * PE 侧姿态 flags(DATA_FLAGS 字节):潜行/疾跑位,供 AddPlayer 与 SetEntityData 共用
	 */
	private function pePoseFlags() : int{
		$flags = 0;
		if($this->sneaking){
			$flags |= 1 << Entity::DATA_FLAG_SNEAKING;
		}
		if($this->sprinting){
			$flags |= 1 << Entity::DATA_FLAG_SPRINTING;
		}
		return $flags;
	}

	/**
	 * 潜行/疾跑姿态变化广播给 PE 玩家(此前标志只写不读,PE 端看不到姿态)
	 */
	private function broadcastPePose(){
		if($this->peEntityId === 0){
			return;
		}
		$pk = new \pocketmine\network\protocol\SetEntityDataPacket();
		$pk->eid = $this->peEntityId;
		$pk->metadata = [
			Entity::DATA_FLAGS => [Entity::DATA_TYPE_BYTE, $this->pePoseFlags()],
		];
		Server::broadcastPacket($this->peObservers(), $pk);
	}

	/**
	 * 把某 Java 玩家的潜行/疾跑姿态发给本客户端(entity_metadata index0 flags + index6 pose)。
	 * 1.19.2 flags 位:潜行 0x02 / 疾跑 0x08;pose:standing=0 / sneaking=5,metadata type pose=18。
	 */
	private function sendJavaPose(JavaSession $from){
		$m = new JavaBinaryStream();
		$m->writeVarInt($from->getEntityId());
		$m->writeByte(0); //index 0: entity flags
		$m->writeVarInt(0); //type: byte
		$m->writeByte(($from->sneaking ? 0x02 : 0) | ($from->sprinting ? 0x08 : 0));
		$m->writeByte(6); //index 6: pose
		$m->writeVarInt(18); //type: pose
		$m->writeVarInt($from->sneaking ? 5 : 0);
		$m->writeByte(0xff); //metadata 结束标记
		$this->sendPacket(0x50, $m->getBuffer()); //entity_metadata
	}

	/**
	 * 安全取方块 id:越界/区块未加载返回 0(空气),不触发生成
	 */
	private function blockIdAtSafe($level, float $x, float $y, float $z) : int{
		$by = (int)floor($y);
		if($level === null or $by < 0 or $by > 127){
			return 0;
		}
		$bx = (int)floor($x);
		$bz = (int)floor($z);
		if(!$level->isChunkLoaded($bx >> 4, $bz >> 4)){
			return 0;
		}
		return $level->getBlockIdAt($bx, $by, $bz);
	}

	/**
	 * 玩家 AABB(宽 0.6,高 $height)放在 ($x,$y,$z) 是否不与方块碰撞箱相交。
	 * 用方块自身 boundingBox(台阶/楼梯/门等半高形状按其盒子算),液体/蛛网不挡。
	 * 区块未加载的格子跳过(无法验证时不误杀)。
	 */
	private function fitsAt($level, float $x, float $y, float $z, float $height) : bool{
		if($level === null){
			return true;
		}
		$half = 0.29; //真实半宽 0.3,留 0.01 容差防贴墙浮点误判
		$bb = new \pocketmine\math\AxisAlignedBB($x - $half, $y, $z - $half, $x + $half, $y + $height - 0.02, $z + $half);
		$x0 = (int)floor($x - $half); $x1 = (int)floor($x + $half);
		$y0 = (int)floor($y); $y1 = (int)floor($y + $height - 0.02);
		$z0 = (int)floor($z - $half); $z1 = (int)floor($z + $half);
		for($bx = $x0; $bx <= $x1; ++$bx){
			for($bz = $z0; $bz <= $z1; ++$bz){
				if(!$level->isChunkLoaded($bx >> 4, $bz >> 4)){
					continue;
				}
				for($by = $y0; $by <= $y1; ++$by){
					if($by < 0 or $by > 127){
						continue;
					}
					$id = $level->getBlockIdAt($bx, $by, $bz);
					if($id === 0 or $id === 8 or $id === 9 or $id === 10 or $id === 11 or $id === 30){
						continue; //空气/水/岩浆/蛛网不构成碰撞
					}
					//无碰撞或矮于半格的功能/装饰方块:核心未重写其 boundingBox(默认整格),
					//若按整格算,站在地毯/雪层/压力板/轨道上会被误判相交。排除它们只
					//轻微弱化爬行校验(通道仍被周围实心块挡住),不影响高度公平性。
					static $noCollide = [6 => 1, 27 => 1, 28 => 1, 31 => 1, 32 => 1, 37 => 1, 38 => 1,
						39 => 1, 40 => 1, 50 => 1, 55 => 1, 59 => 1, 63 => 1, 66 => 1, 68 => 1, 69 => 1,
						70 => 1, 72 => 1, 75 => 1, 76 => 1, 77 => 1, 78 => 1, 83 => 1, 93 => 1, 94 => 1,
						104 => 1, 105 => 1, 115 => 1, 116 => 1, 117 => 1, 118 => 1, 127 => 1, 131 => 1,
						132 => 1, 140 => 1, 141 => 1, 142 => 1, 143 => 1, 144 => 1, 145 => 1, 147 => 1,
						148 => 1, 149 => 1, 150 => 1, 151 => 1, 154 => 1, 157 => 1, 175 => 1, 244 => 1];
					if(isset($noCollide[$id])){
						continue;
					}
					$box = $level->getBlock(new Vector3($bx, $by, $bz))->getBoundingBox();
					if($box !== null and $bb->intersectsWith($box)){
						return false;
					}
				}
			}
		}
		return true;
	}

	/**
	 * 移动违规统一处理:不更新权威位置,回拉客户端(容忍延迟,不踢出)。
	 * lastPositionTime 一并刷新,防违规包靠攒 elapsed 换取更大跳距。
	 */
	private function rejectMove(float $now) : bool{
		$this->lastPositionTime = $now;
		$this->sendPositionCorrection();
		return false;
	}

	/**
	 * 客户端位置更新:脚下落伤害
	 */
	private function handlePosition(float $x, float $y, float $z, bool $onGround) : bool{
		$wasGliding = $this->gliding; //落地包会先清滑翔标志,摔伤豁免用落地前状态
		//底线校验:非有限值/明显越界直接拒绝,不更新权威位置
		if(!is_finite($x) or !is_finite($y) or !is_finite($z)
			or abs($x) > 30000000.0 or abs($z) > 30000000.0 or $y < -64.0 or $y > 512.0){
			$this->sendPositionCorrection();
			return false;
		}
		$now = microtime(true);
		if($this->spawned and ($this->ridingEid !== null or $this->dead)){
			//骑乘位置由载具权威、死亡后不许移动:旧代码整段跳过校验却仍
			//更新权威位置,骑乘/死亡发 position 包即可任意传送
			return false;
		}
		if($this->spawned and $this->lastPositionTime > 0.0){
			$dx = $x - $this->position[0];
			$dy = $y - $this->position[1];
			$dz = $z - $this->position[2];
			$dist = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
			//外层粗拦:16 格瞬时余量 + 80 格/秒,elapsed 封顶 0.5 秒。
			//旧封顶 2 秒=停发 2 秒可瞬移 176 格穿墙且跳过全部细校验
			$elapsedRaw = max(0.0, $now - $this->lastPositionTime);
			if($dist > 16.0 + min(0.5, $elapsedRaw) * 80.0){
				return $this->rejectMove($now);
			}
			//长时间无包(卡顿/切后台/服务端传送后):只做粗拦,细校验状态重置,防误杀
			if($elapsedRaw > 2.0 and $dist > 24.0){
				return $this->rejectMove($now); //长间隔也不许大跳
			}
			if(false){
			}else{
				$level = $this->level();
				$feetId = $this->blockIdAtSafe($level, $x, $y + 0.1, $z);
				$waistId = $this->blockIdAtSafe($level, $x, $y + 0.9, $z);
				$inWater = ($feetId === 8 or $feetId === 9 or $waistId === 8 or $waistId === 9);
				$climbing = ($feetId === 65 or $feetId === 106 or $waistId === 65 or $waistId === 106); //梯子/藤蔓
				$flyingNow = $this->flying and ($this->gamemode === 1 or $this->allowFlight);
				//鞘翅滑翔:穿鞘翅+离地+不在水中才成立;落地/入水/脱下即结束
				if($onGround or $inWater or !$this->wearingElytra()){
					$this->gliding = false;
				}
				$glidingNow = $this->gliding and !$onGround and !$inWater;
				$boosting = $glidingNow and microtime(true) < $this->boostUntil;
				$elapsed = min(1.0, $elapsedRaw);

				//---- 水平速度:按姿态限速(令牌桶)。上限约为原版 1.5 倍,容忍延迟与速度药水;
				//     原版参考:潜行 1.3 / 步行 4.3 / 疾跑 5.6(跳跑约 7.1)/ 疾跑游泳 3.9 / 创造飞行疾跑约 21.8
				if($flyingNow){
					$hCap = 45.0;
				}elseif($glidingNow){
					$hCap = $boosting ? 65.0 : 42.0; //滑翔巡航约 30 格/秒,俯冲/烟花加速更高
				}elseif($inWater){
					$hCap = $this->sneaking ? 3.0 : 5.5; //游泳加速封顶,PE 端水中速度不占劣势
				}elseif($this->sneaking){
					$hCap = 2.8; //潜行必须慢:此前潜行标志不参与校验,可潜行姿态全速跑
				}elseif($this->sprinting){
					$hCap = 9.0;
				}else{
					$hCap = 7.0;
				}
				$this->moveBudget = min($hCap * 0.5 + 1.5, $this->moveBudget + $hCap * $elapsed);
				$hDist = sqrt($dx * $dx + $dz * $dz);
				if($hDist > $this->moveBudget){
					return $this->rejectMove($now);
				}
				$this->moveBudget -= $hDist;

				//---- 垂直速度:上升用令牌桶(跳跃初速约 8.5 格/秒、总高约 1.25);
				//     下落只拦超终端速度(约 78 格/秒)的瞬移
				if($flyingNow){
					$upRate = 45.0; $upMax = 22.0;
				}elseif($boosting){
					$upRate = 14.0; $upMax = 8.0; //烟花加速可爬升
				}elseif($glidingNow){
					$upRate = 0.5; $upMax = 0.5; //无动力滑翔不得净爬升(旧 3 格/秒可永久巡航升空)
				}elseif($inWater or $climbing){
					$upRate = 4.0; $upMax = 2.0; //水中上浮/攀爬约 2.4 格/秒
				}else{
					$upRate = 9.0; $upMax = 1.6;
				}
				$this->upBudget = min($upMax, $this->upBudget + $upRate * $elapsed);
				if($dy > 0.0){
					if($dy > $this->upBudget){
						return $this->rejectMove($now);
					}
					$this->upBudget -= $dy;
				}elseif($dy < -(85.0 * $elapsed + 4.0)){
					return $this->rejectMove($now);
				}

				//onGround 不能全信客户端:脚下无支撑时按离地处理,
				//否则恒报 true 可无限爬升+悬停
				if($onGround and !$inWater and !$climbing and !$flyingNow){
					$supportId = $this->blockIdAtSafe($level, $x, $y - 0.5, $z);
					if($supportId === 0 or $supportId === 8 or $supportId === 9){
						$onGround = false;
					}
				}
				//---- 空中合理性:离地后总上升超过跳跃极限(粘液块弹跳除外)、或长时间悬停,视为飞行作弊
				if($onGround or $inWater or $climbing or $flyingNow or $glidingNow or $feetId === 30){
					$this->airborneSince = null;
				}else{
					if($this->airborneSince === null){
						$this->airborneSince = $now;
						$this->airborneBaseY = $this->position[1];
						$this->airborneMaxY = $y;
					}
					if($y > $this->airborneMaxY){
						$this->airborneMaxY = $y;
					}
					$belowId = $this->blockIdAtSafe($level, $x, $this->airborneBaseY - 0.5, $z);
					if($belowId === 165){
						$this->airborneBaseY = $y; //粘液块弹跳:重置基准,允许高弹
						$this->airborneMaxY = $y;
					}elseif($this->airborneMaxY - $this->airborneBaseY > 2.6){
						return $this->rejectMove($now); //二段跳/直飞上升
					}
					if($now - $this->airborneSince > 6.0 and $y >= $this->airborneBaseY - 2.0){
						return $this->rejectMove($now); //悬停(正常下落 6 秒早已落地或远低于起点)
					}
				}

				//---- 碰撞箱高度:站立 1.8 / 潜行 1.5。1 格高通道(爬行/游泳姿态 0.6)双端都不许过;
				//     已在 1.5 净空里被迫潜行时(松开潜行键客户端仍保持姿态)不误杀
				//路径扫掠:只查落点可单包穿数格厚墙,中点再验一次
				if($hDist > 1.0 and !$this->fitsAt($level, ($x + $this->position[0]) / 2, ($y + $this->position[1]) / 2, ($z + $this->position[2]) / 2, 1.5)){
					return $this->rejectMove($now);
				}
				if(!$this->fitsAt($level, $x, $y, $z, 1.8)){
					$forcedSneak = !$this->fitsAt($level, $this->position[0], $this->position[1], $this->position[2], 1.8);
					if((!$this->sneaking and !$forcedSneak) or !$this->fitsAt($level, $x, $y, $z, 1.5)){
						return $this->rejectMove($now);
					}
					if($forcedSneak and !$this->sneaking){
						$this->sneaking = true; //与客户端被迫潜行姿态对齐,PE 端同步可见
						$this->broadcastPePose();
					}
				}
			}
		}
		$this->lastPositionTime = $now;
		$this->position = [$x, $y, $z];
		//下落途中入水/岩浆/蛛网:重置落点(原版行为,液体缓冲摔伤)
		if(!$onGround and $this->fallStartY !== null){
			$level = $this->level();
			if($level !== null){
				$bx = (int)floor($x);
				$by = (int)floor($y);
				$bz = (int)floor($z);
				if($by >= 0 and $by <= 127){
					$in = $level->getBlockIdAt($bx, $by, $bz);
					$feet = $by > 0 ? $level->getBlockIdAt($bx, $by - 1, $bz) : 0;
					if($in === 8 or $in === 9 or $in === 10 or $in === 11 or $in === 30
						or $feet === 8 or $feet === 9 or $feet === 10 or $feet === 11){
						$this->fallStartY = null; //液体缓冲,不计摔伤
					}
				}
			}
		}
		if(!$onGround){
			if($this->fallStartY === null or $y > $this->fallStartY){
				$this->fallStartY = $y;
			}
		}elseif($this->fallStartY !== null){
			$fall = $this->fallStartY - $y;
			$this->fallStartY = null;
			if($fall > 3.0){
				//落地格仍是液体(浅水落地):同样缓冲
				$level = $this->level();
				$buffered = false;
				if($level !== null){
					$bx = (int)floor($x);
					$by = (int)floor($y);
					$bz = (int)floor($z);
					if($by >= 0 and $by <= 127){
						$in = $level->getBlockIdAt($bx, $by, $bz);
						$feet = $by > 0 ? $level->getBlockIdAt($bx, $by - 1, $bz) : 0;
						$buffered = ($in === 8 or $in === 9 or $in === 10 or $in === 11 or $feet === 8 or $feet === 9 or $feet === 10 or $feet === 11);
					}
				}
				if(!$buffered and !$wasGliding){
					$this->damage((float)floor($fall - 3.0), "摔死了", "fall");
				}
				$this->gliding = false;
			}
		}
		$this->lastOnGround = $onGround;
		$this->onGround = $onGround;
		return true;
	}

	/**
	 * 位置被拒绝时把客户端拉回服务端权威位置(1 秒至多一次)
	 */
	private function sendPositionCorrection(){
		$now = microtime(true);
		if($now - $this->lastPositionCorrection < 1.0){
			return;
		}
		$this->lastPositionCorrection = $now;
		$body = new JavaBinaryStream();
		$body->writeDouble($this->position[0]);
		$body->writeDouble($this->position[1]);
		$body->writeDouble($this->position[2]);
		$body->writeFloat($this->yaw);
		$body->writeFloat($this->pitch);
		$body->writeByte(0);
		$body->writeVarInt(mt_rand(2, 1000000));
		$body->writeBool(false);
		$this->sendPacket(0x39, $body->getBuffer()); //position teleport
	}

	/**
	 * 消耗主手/副手的不死图腾并触发保命效果,返回是否触发。
	 * 血量置 1 + 再生 II 45s/吸收 II 5s/抗火 40s(1.19 原版数值);
	 * entity_status(0x1a)状态码 35 = 图腾动画+音效,客户端自演。
	 */
	private function consumeJavaTotem() : bool{
		$totemId = JavaBlockMap::blockItemId("totem_of_undying");
		if($totemId === null){
			return false;
		}
		foreach([36 + $this->heldSlot, 45] as $slot){
			$item = $this->inventory[$slot] ?? null;
			if($item === null or $item[0] !== $totemId){
				continue;
			}
			if($item[1] > 1){
				$item[1]--;
				$this->inventory[$slot] = $item;
			}else{
				$this->inventory[$slot] = null;
			}
			$this->javaHealth = 1.0;
			$body = new JavaBinaryStream();
			$body->writeInt($this->entityId);
			$body->writeByte(35); //entity status: totem of undying
			$this->sendPacket(0x1a, $body->getBuffer()); //entity_status
			//效果注册进 commandEffects 真结算(再生回血/吸收血池/抗火),
			//此前只发包不结算,图腾的再生与吸收心都是假的
			$this->addCommandEffect(\pocketmine\entity\Effect::getEffect(\pocketmine\entity\Effect::REGENERATION)->setAmplifier(1)->setDuration(900));
			$this->addCommandEffect(\pocketmine\entity\Effect::getEffect(\pocketmine\entity\Effect::ABSORPTION)->setAmplifier(1)->setDuration(100));
			$this->addCommandEffect(\pocketmine\entity\Effect::getEffect(\pocketmine\entity\Effect::FIRE_RESISTANCE)->setAmplifier(0)->setDuration(800));
			$this->sendInventory();
			$this->sendHealth();
			return true;
		}
		return false;
	}

	/** 盔甲名 -> 护甲点数(与 PE Armor::getArmorValue 同表;鞘翅 0) */
	public static function armorPointsForName($name) : int{
		static $table = [
			"leather_helmet" => 1, "leather_chestplate" => 3, "leather_leggings" => 2, "leather_boots" => 1,
			"golden_helmet" => 2, "golden_chestplate" => 5, "golden_leggings" => 3, "golden_boots" => 1,
			"chainmail_helmet" => 2, "chainmail_chestplate" => 5, "chainmail_leggings" => 4, "chainmail_boots" => 1,
			"iron_helmet" => 2, "iron_chestplate" => 6, "iron_leggings" => 5, "iron_boots" => 2,
			"diamond_helmet" => 3, "diamond_chestplate" => 8, "diamond_leggings" => 6, "diamond_boots" => 3,
			"netherite_helmet" => 3, "netherite_chestplate" => 8, "netherite_leggings" => 6, "netherite_boots" => 3,
			"turtle_helmet" => 2,
		];
		return $table[$name] ?? 0;
	}

	/** 当前盔甲总点数(槽 5-8) */
	private function armorPoints() : int{
		$points = 0;
		for($slot = 5; $slot <= 8; ++$slot){
			$item = $this->inventory[$slot] ?? null;
			if($item !== null){
				$points += self::armorPointsForName(JavaBlockMap::itemIdToName($item[0]));
			}
		}
		return $points;
	}

	/** 盔甲磨损:每件 +1 耐久损耗(耐久附魔按 PE Armor::useOn 概率表免耗),耗尽碎裂 */
	private function wearArmor(){
		$changed = false;
		static $unbreakingChance = [100, 80, 73, 70]; //实际磨损概率%
		for($slot = 5; $slot <= 8; ++$slot){
			$item = $this->inventory[$slot] ?? null;
			if($item === null or self::armorPointsForName(JavaBlockMap::itemIdToName($item[0])) <= 0){
				continue;
			}
			$unbreaking = 0;
			foreach($item[2]["ench"] ?? [] as $e){
				if($e[0] === "minecraft:unbreaking"){
					$unbreaking = max(0, min(3, (int)$e[1]));
				}
			}
			if(mt_rand(1, 100) > $unbreakingChance[$unbreaking]){
				continue;
			}
			$tag = $item[2] ?? [];
			$tag["damage"] = (int)($tag["damage"] ?? 0) + 1;
			$max = self::javaToPeItem($item)->getMaxDurability();
			if(is_numeric($max) and $max > 0 and $tag["damage"] >= $max){
				$this->inventory[$slot] = null; //碎裂
			}else{
				$item[2] = $tag;
				$this->inventory[$slot] = $item;
			}
			$changed = true;
		}
		if($changed){
			$this->sendInventory();
			$this->broadcastEquipment();
		}
	}

	/**
	 * 统一扣血入口
	 * @param string $cause generic|fall|fire|explosion|projectile|starve|magic|poison|wither|void
	 * 结算顺序:创造豁免 -> 抗火/抗性 -> 盔甲减伤+磨损 -> 保护 EPF ->
	 * 盾牌格挡 -> 0.5s 无敌帧补差 -> 图腾 -> 吸收血池 -> 血量。
	 * 此前 Java 端无盔甲减伤/磨损、无创造豁免、无无敌帧、吸收不结算。
	 */
	public function damage(float $amount, string $reason = "死了", string $cause = "generic", ?array $attackerPos = null, bool $isAxe = false){
		if($this->dead or $amount <= 0){
			return;
		}
		//创造豁免(虚空除外,与 PE Player::attack 一致;/kill 走 setHealth)
		if($this->gamemode === 1 and $cause !== "void"){
			return;
		}
		//抗火:火伤全免
		if($cause === "fire" and $this->commandEffectAmplifier(\pocketmine\entity\Effect::FIRE_RESISTANCE) >= 0){
			return;
		}
		//抗性:每级 -20%(虚空/饥饿不减)
		if($cause !== "void" and $cause !== "starve"){
			$amp = $this->commandEffectAmplifier(\pocketmine\entity\Effect::DAMAGE_RESISTANCE);
			if($amp >= 0){
				$amount *= max(0.0, 1.0 - 0.20 * ($amp + 1));
				if($amount <= 0){
					return;
				}
			}
		}
		//盔甲减伤+磨损:与 PE EntityDamageEvent 同公式(每点 -4%,封顶 20 点);
		//摔落/饥饿/魔法/毒/凋零/虚空不吃盔甲(原版)
		if($cause === "generic" or $cause === "projectile" or $cause === "explosion" or $cause === "fire"){
			$points = $this->armorPoints();
			if($points > 0){
				$amount *= 1.0 - 0.04 * min(20, $points);
				$this->wearArmor();
			}
		}
		if($cause !== "starve" and $cause !== "void"){
			$epf = $this->armorEnchantLevel("minecraft:protection");
			if($cause === "fall"){
				$epf = $this->armorEnchantLevel("minecraft:feather_falling") * 3;
			}elseif($cause === "fire"){
				$epf += $this->armorEnchantLevel("minecraft:fire_protection") * 2;
			}elseif($cause === "explosion"){
				$epf += $this->armorEnchantLevel("minecraft:blast_protection") * 2;
			}elseif($cause === "projectile"){
				$epf += $this->armorEnchantLevel("minecraft:projectile_protection") * 2;
			}
			if($epf > 0){
				$amount *= 1.0 - min(20, $epf) / 25.0;
			}
		}
		//盾牌格挡:正面近战/投射物/爆炸全额抵消(原版),扣盾耐久;斧命中破盾 5 秒
		if($this->isBlocking() and ($cause === "generic" or $cause === "projectile" or $cause === "explosion")
			and $this->isFrontal($attackerPos)){
			$slot = $this->handSlot($this->blockingHand);
			$shield = $this->inventory[$slot];
			$tag = $shield[2] ?? [];
			$tag["damage"] = (int)($tag["damage"] ?? 0) + max(1, (int)ceil($amount));
			if($tag["damage"] >= 336){
				$this->inventory[$slot] = null;
				$this->stopBlocking();
			}else{
				$shield[2] = $tag;
				$this->inventory[$slot] = $shield;
			}
			if($isAxe){
				$this->shieldCooldownUntil = microtime(true) + 5.0;
				$this->stopBlocking();
				$this->playBlockSoundAt($this->position[0], $this->position[1], $this->position[2], "minecraft:item.shield.break");
			}else{
				$this->playBlockSoundAt($this->position[0], $this->position[1], $this->position[2], "minecraft:item.shield.block");
			}
			$this->sendInventory();
			$this->broadcastEquipment();
			return;
		}
		//受击无敌帧 0.5s 补差:弱于上次全免,强于上次只结算差额(原版);
		//饥饿/毒/凋零/虚空不走无敌帧(周期伤害靠自身间隔)
		if($cause !== "starve" and $cause !== "poison" and $cause !== "wither" and $cause !== "void"){
			$now = microtime(true);
			if($now - $this->lastHurtTime < 0.5){
				if($amount <= $this->lastHurtAmount){
					return;
				}
				$dealt = $amount - $this->lastHurtAmount;
				$this->lastHurtAmount = $amount;
				$amount = $dealt;
			}else{
				$this->lastHurtTime = $now;
				$this->lastHurtAmount = $amount;
			}
		}
		//不死图腾:致命伤害拦截(吸收池先挡,挡得住不耗图腾;虚空不救)
		if($cause !== "void" and $amount >= $this->javaHealth + $this->absorptionHealth and $this->consumeJavaTotem()){
			return;
		}
		//吸收血池先结算(虚空不吃吸收)
		if($cause !== "void" and $this->absorptionHealth > 0){
			$absorbed = min($this->absorptionHealth, $amount);
			$this->absorptionHealth -= $absorbed;
			$amount -= $absorbed;
			$this->sendAbsorptionMetadata();
			if($amount <= 0){
				$this->sendHealth();
				return;
			}
		}
		$this->javaHealth = max(0.0, $this->javaHealth - $amount);
		$this->sendHealth();
		if($this->javaHealth <= 0.0){
			$this->die($reason);
		}
	}

	/** 切维度/重生前清理:关窗退物(防跨维度写回复制)+注销旧维度ChunkLoader */
	private function clearDimensionState(){
		try{
			$this->closeWindow();
		}catch(\Throwable $e){
		}
		$old = $this->level();
		if($old !== null){
			foreach(array_keys($this->sentChunks) as $key){
				list($kx, $kz) = explode(",", $key);
				$old->unregisterChunkLoader($this, (int)$kx, (int)$kz);
			}
		}
		$this->sentChunks = [];
		$this->peEntities = [];
		$this->pePlayers = [];
		$this->javaPlayerPos = []; //旧维度 Java 玩家实体随 respawn 包清掉
		$this->equipCache = [];
		$this->peDeathTimes = [];
		$this->mobAttackCd = [];
		$this->creeperFuse = [];
		$this->chunkScanCenter = null;
		$this->chunkScanComplete = false;
		//chunkRequestSeq不重置:序号单调,旧维度迟到回调自动失效
	}

	/**
	 * 死亡:血量置 0 并发送 death_combat_event,等待客户端 respawn
	 */
	private function die(string $message, int $killerEntityId = 0){
		$this->dismountPeEntity(); //死亡下船,防 respawn 后被拉回船
		try{
			$this->closeWindow(); //死亡关窗,防死后远程成交/跨维度写回
		}catch(\Throwable $e){
		}
		if($this->dead){
			return;
		}
		$this->dead = true;
		$this->javaHealth = 0.0;
		$this->absorptionHealth = 0.0;
		$this->commandEffects = []; //死亡清效果(原版)
		//死亡掉落与 PE 对齐 keepInventory:此前 Java 死亡不掉物品不掉经验,
		//与 PE 玩家同服不同规则。创造不掉;keepInventory 开则全保留。
		$server = Server::getInstance();
		if($this->gamemode !== 1 and !$server->keepInventory){
			$level = $this->level();
			if($level !== null){
				foreach($this->inventory as $slot => $item){
					if($item === null){
						continue;
					}
					$peItem = self::javaToPeItem($item);
					if($peItem->getId() > 0 and $peItem->getCount() > 0){
						$level->dropItem(new \pocketmine\math\Vector3(
							$this->position[0], $this->position[1] + 0.5, $this->position[2]), $peItem, null, 10);
					}
				}
			}
			$this->inventory = [];
			if($server->expEnabled and $this->exp > 0){
				if($level !== null){
					$level->spawnXPOrb(new \pocketmine\math\Vector3(
						$this->position[0], $this->position[1] + 0.2, $this->position[2]), min($this->exp, 100));
				}
				$this->exp = 0; //经验清零(与 PE 一致,掉落上限 100)
			}
		}
		//1.19.2: 先发 death_combat_event(0x36) 提供死亡消息,再发 update_health(health=0) 触发死亡屏幕
		$body = new JavaBinaryStream();
		$body->writeVarInt($this->entityId);
		$body->writeInt($killerEntityId);
		$body->writeString(json_encode(["text" => $message], JSON_UNESCAPED_UNICODE));
		$this->sendPacket(0x36, $body->getBuffer()); //death_combat_event
		$this->sendHealth(); //update_health(health=0):触发死亡屏幕
		$this->sendInventory();
		$this->addExp(0); //同步经验条(清零后)
		$this->savePlayerData(); //掉落结果落盘,防重连恢复物品
		Server::getInstance()->getLogger()->info("[Java] {$this->username} $message");
	}

	/**
	 * 客户端 perform_respawn:重置状态并回到出生点(带出生点维度)
	 */
	private function respawn(){
		$oldLevel = $this->getLevel();
		$this->dead = false;
		$this->javaHealth = 20.0;
		$this->food = 20;
		$this->saturation = 5.0;
		$this->absorptionHealth = 0.0;
		$this->lastHurtTime = 0.0;
		$this->lastHurtAmount = 0.0;
		$this->fallStartY = null;
		$this->lastHungerTick = 0;
		$this->lastStarveDamage = 0;
		$this->clearDimensionState();
		//出生点维度:床/spawnpoint 设在哪个 level 就回哪个;无个人出生点回主世界
		$server = Server::getInstance();
		$targetLevel = null;
		if($this->customSpawn !== null and $this->customSpawnLevel !== null){
			$targetLevel = $server->getLevelByName($this->customSpawnLevel);
		}
		if($targetLevel === null){
			$targetLevel = $server->getDefaultLevel();
			if($this->customSpawn === null){
				$this->position = $this->spawnPoint;
			}else{
				$this->position = $this->customSpawn;
			}
		}else{
			$this->position = $this->customSpawn ?? $this->spawnPoint;
		}
		$this->currentLevel = ($targetLevel === $server->getDefaultLevel()) ? null : $targetLevel;
		$this->lastDimensionSwitch = microtime(true);
		$this->updateBossBar(null);

		$p = new JavaBinaryStream();
		$p->writeVarInt($this->dimensionTypeId());
		$p->writeString($this->dimensionName());
		$p->writeLong(0); //hashed seed
		$p->writeUByte($this->gamemode); //gamemode
		$p->writeByte(-1); //previous gamemode
		$p->writeBool(false); //is debug
		$p->writeBool(false); //is flat
		$p->writeBool(false); //copy metadata
		$p->writeBool(false); //no death location
		$this->sendPacket(0x3e, $p->getBuffer()); //respawn

		$this->sendHealth();
		$body = new JavaBinaryStream();
		$body->writeDouble($this->position[0]);
		$body->writeDouble($this->position[1]);
		$body->writeDouble($this->position[2]);
		$body->writeFloat($this->yaw);
		$body->writeFloat($this->pitch);
		$body->writeByte(0);
		$body->writeVarInt(mt_rand(2, 1000000));
		$body->writeBool(false);
		$this->sendPacket(0x39, $body->getBuffer());
		$vp = new JavaBinaryStream();
		$vp->writeVarInt(((int)floor($this->position[0])) >> 4);
		$vp->writeVarInt(((int)floor($this->position[2])) >> 4);
		$this->sendPacket(0x4b, $vp->getBuffer()); //update_view_position
		$this->sendInventory();
		$this->notifyObserversDimensionChange($oldLevel, $this->getLevel());
		$this->savePlayerData();
	}

	/**
	 * 切换维度:respawn 包(新维度)+ 清区块/实体缓存 + 位置传送,
	 * 区块由 tickWorld 全量重发。target=null 表示回主世界。
	 * 观察者通知:旧维度 despawn、新维度 spawn(见 notifyObserversDimensionChange)。
	 */
	private function switchDimension($targetLevel, array $pos){
		$oldLevel = $this->getLevel();
		$this->dismountPeEntity();
		$this->clearDimensionState();
		$this->currentLevel = $targetLevel;
		$this->position = $pos;
		$this->fallStartY = null;
		$this->lastDimensionSwitch = microtime(true);
		$dim = $this->dimensionName();
		$p = new JavaBinaryStream();
		$p->writeVarInt($this->dimensionTypeId()); //dimension type id(codec 注册序)
		$p->writeString($dim);
		$p->writeLong(0);
		$p->writeUByte($this->gamemode);
		$p->writeByte(-1);
		$p->writeBool(false);
		$p->writeBool(false);
		$p->writeBool(true); //copy metadata(保留血量/经验)
		$p->writeBool(false);
		$this->sendPacket(0x3e, $p->getBuffer()); //respawn
		$body = new JavaBinaryStream();
		$body->writeDouble($pos[0]);
		$body->writeDouble($pos[1]);
		$body->writeDouble($pos[2]);
		$body->writeFloat($this->yaw);
		$body->writeFloat($this->pitch);
		$body->writeByte(0);
		$body->writeVarInt(mt_rand(2, 1000000));
		$body->writeBool(false);
		$this->sendPacket(0x39, $body->getBuffer()); //position
		$vp = new JavaBinaryStream();
		$vp->writeVarInt(((int)floor($pos[0])) >> 4);
		$vp->writeVarInt(((int)floor($pos[2])) >> 4);
		$this->sendPacket(0x4b, $vp->getBuffer()); //update_view_position
		$this->sendHealth();
		$this->sendInventory();
		$this->notifyObserversDimensionChange($oldLevel, $this->getLevel());
		$this->savePlayerData(); //维度+位置落盘,重连恢复所在维度
	}

	/** 踩末地传送门方块 -> 切维度;在末地时同步龙 boss 血条 */
	private function tickEndPortal(){
		if($this->dead or !$this->worldReady){
			return;
		}
		$server = Server::getInstance();
		$level = $this->level();
		//boss 血条
		$dragon = null;
		if($level !== null and $server->endLevel !== null and $level === $server->endLevel){
			foreach($level->getEntities() as $e){
				if($e instanceof \pocketmine\entity\EnderDragon and $e->isAlive()){
					$dragon = $e;
					break;
				}
			}
		}
		$this->updateBossBar($dragon);
		if(!$server->endEnabled or $server->endLevel === null or $level === null){
			return;
		}
		if(microtime(true) - $this->lastDimensionSwitch < 3.0){
			return;
		}
		$bx = (int)floor($this->position[0]);
		$by = (int)floor($this->position[1]);
		$bz = (int)floor($this->position[2]);
		if($level->getBlockIdAt($bx, $by, $bz) !== 119){ //END_PORTAL
			return;
		}
		if($level !== $server->endLevel){
			$this->switchDimension($server->endLevel, [
				\pocketmine\level\generator\End::SPAWN_X + 0.5,
				(float)\pocketmine\level\generator\End::SPAWN_Y,
				\pocketmine\level\generator\End::SPAWN_Z + 0.5,
			]);
			\pocketmine\entity\EnderDragon::ensureFight($server->endLevel);
		}elseif(\pocketmine\entity\EnderDragon::isDefeated($server->endLevel)){
			//出口门激活门控:龙未击败(战斗状态)时不传送(原版);
			//回个人出生点所在维度,无则主世界出生点
			$spawnLevel = ($this->customSpawn !== null and $this->customSpawnLevel !== null)
				? $server->getLevelByName($this->customSpawnLevel) : null;
			if($spawnLevel !== null){
				$this->switchDimension($spawnLevel === $server->getDefaultLevel() ? null : $spawnLevel, $this->customSpawn);
			}else{
				$this->switchDimension(null, $this->customSpawn ?? $this->spawnPoint);
			}
		}
	}

	/** 龙血条即时同步(统一注册表;常规刷新走 tickBossBars desired-set) */
	private function updateBossBar($dragon){
		$desired = [];
		foreach($this->bossBars as $key => $uuid){
			if($key !== "dragon"){
				$desired[$key] = ["", 1.0, 0]; //占位防误删,标题/血量下个 tick 刷新
			}
		}
		if($dragon !== null){
			$desired["dragon"] = ["Ender Dragon", max(0.0, min(1.0, $dragon->getHealth() / 200.0)), 2];
		}
		//只处理 dragon 条目的增删,其余条目不发包:临时摘出非 dragon 已显示项
		$keep = $this->bossBars;
		$this->bossBars = isset($keep["dragon"]) ? ["dragon" => $keep["dragon"]] : [];
		$only = isset($desired["dragon"]) ? ["dragon" => $desired["dragon"]] : [];
		$this->syncBossBars($only);
		$this->bossBars = array_merge($keep, $this->bossBars);
		if(!isset($only["dragon"])){
			unset($this->bossBars["dragon"]);
		}
	}

	/**
	 * 使用手持物品:当前只支持食物
	 */

	/** 胸甲槽(6)是否穿着可用鞘翅(耐久未耗尽) */
	private function wearingElytra() : bool{
		$chest = $this->inventory[6] ?? null;
		if($chest === null or JavaBlockMap::itemIdToName($chest[0]) !== "elytra"){
			return false;
		}
		return (int)($chest[2]["damage"] ?? 0) < 432;
	}

	/** 滑翔耐久:每 20 tick(1 秒)损耗 1 点(原版),耗尽停止滑翔 */
	private function tickGlide(){
		if(!$this->gliding){
			return;
		}
		if(++$this->glideTick % 20 !== 0){
			return;
		}
		$chest = $this->inventory[6] ?? null;
		if($chest === null){
			$this->gliding = false;
			return;
		}
		if($this->gamemode !== 1){
			$chest[2]["damage"] = (int)($chest[2]["damage"] ?? 0) + 1;
			$this->inventory[6] = $chest;
			$this->sendInventory();
			if($chest[2]["damage"] >= 432){
				$this->gliding = false;
			}
		}
	}

	/** 手 -> 背包槽:0=主手(36+heldSlot) 1=副手(45) */
	private function handSlot(int $hand) : int{
		return $hand === 1 ? 45 : 36 + $this->heldSlot;
	}

	/** 是否正在有效格挡(举盾满 5 tick 且盾还在该手、未被破盾) */
	public function isBlocking() : bool{
		if($this->blockingSince <= 0.0 or microtime(true) - $this->blockingSince < 0.25){
			return false;
		}
		$item = $this->inventory[$this->handSlot($this->blockingHand)] ?? null;
		return $item !== null and JavaBlockMap::itemIdToName($item[0]) === "shield";
	}

	/** 攻击者是否在正面半球(盾牌只挡正面) */
	private function isFrontal(?array $attackerPos) : bool{
		if($attackerPos === null){
			return true; //无来源信息(爆炸中心/怪物)默认可挡
		}
		$dx = $attackerPos[0] - $this->position[0];
		$dz = $attackerPos[2] - $this->position[2];
		$len = sqrt($dx * $dx + $dz * $dz);
		if($len < 0.001){
			return true;
		}
		//Java yaw:0=南(+Z) 90=西(-X);朝向向量 (-sin, cos)
		$fx = -sin($this->yaw / 180 * M_PI);
		$fz = cos($this->yaw / 180 * M_PI);
		return ($dx * $fx + $dz * $fz) / $len > 0.0;
	}

	private function stopBlocking(){
		if($this->blockingSince > 0.0){
			$this->blockingSince = 0.0;
			$this->broadcastHandActive();
		}
	}

	/** 广播装备(主手/副手/盔甲)给其他 Java 会话 + PE 主手 */
	public function broadcastEquipment(){
		foreach(Server::getInstance()->getInterfaces() as $interface){
			if($interface instanceof JavaInterface){
				$interface->broadcastJavaEquipment($this);
			}
		}
		if($this->peEntityId !== 0){
			$held = $this->inventory[36 + $this->heldSlot] ?? null;
			$pk = new \pocketmine\network\protocol\MobEquipmentPacket();
			$pk->eid = $this->peEntityId;
			$pk->item = $held === null ? Item::get(0, 0, 0) : self::javaToPeItem($held);
			$pk->slot = $this->heldSlot;
			$pk->selectedSlot = $this->heldSlot;
			Server::broadcastPacket($this->peObservers(), $pk); //装备只发同维度 PE
		}
	}

	/** 把某 Java 玩家的装备发给本客户端(entity_equipment 0x53) */
	public function sendEquipmentOf(JavaSession $other){
		$map = [0 => 36 + $other->heldSlot, 1 => 45, 2 => 8, 3 => 7, 4 => 6, 5 => 5];
		foreach($map as $equipSlot => $invSlot){
			$b = new JavaBinaryStream();
			$b->writeVarInt($other->getEntityId());
			$b->writeVarInt($equipSlot);
			$this->writeSlot($b, $other->inventory[$invSlot] ?? null);
			$this->sendPacket(0x53, $b->getBuffer());
		}
	}

	private function broadcastHandActive(){
		foreach(Server::getInstance()->getInterfaces() as $interface){
			if($interface instanceof JavaInterface){
				$interface->broadcastJavaHandActive($this);
			}
		}
	}

	/** 烟花火箭:滑翔中加速(时长随 Flight),地面放烟花粒子+音效;消耗 1 个 */
	private function useFirework(int $slot, array $item){
		$flight = max(1, min(3, (int)($item[2]["flight"] ?? 1)));
		if($this->gliding){
			$this->boostUntil = microtime(true) + 0.5 + $flight * 0.5;
		}
		//音效(named_sound_effect 字符串路径)
		$b = new JavaBinaryStream();
		$b->writeString("minecraft:entity.firework_rocket.launch");
		$b->writeVarInt(0);
		$b->writeInt((int)($this->position[0] * 8));
		$b->writeInt((int)($this->position[1] * 8));
		$b->writeInt((int)($this->position[2] * 8));
		$b->writeFloat(1.0);
		$b->writeFloat(1.0);
		$this->sendPacket(0x17, $b->getBuffer());
		//PE 端粒子(Java 粒子注册表 id 无本地依据,不发 world_particles 防错位)
		$level = $this->level();
		if($level !== null){
			$pos = new \pocketmine\math\Vector3($this->position[0], $this->position[1] + 1, $this->position[2]);
			$level->addParticle(new \pocketmine\level\particle\HugeExplodeParticle($pos));
		}
		if($this->gamemode !== 1){
			$item[1]--;
			$this->inventory[$slot] = $item[1] > 0 ? $item : null;
			$this->sendInventory();
		}
	}

	/** 把某 Java 玩家的 hand-active(举盾/拉弓)发给本客户端:metadata index 8 */
	public function sendHandActiveOf(JavaSession $other){
		$flags = 0;
		if($other->blockingSince > 0.0){
			$flags = 1 | ($other->blockingHand === 1 ? 2 : 0);
		}elseif($other->useStartTime > 0.0){
			$flags = 1 | ($other->useHand === 1 ? 2 : 0);
		}
		$m = new JavaBinaryStream();
		$m->writeVarInt($other->getEntityId());
		$m->writeVarInt(8); //LivingEntity flags
		$m->writeVarInt(0); //type byte
		$m->writeByte($flags);
		$m->writeByte(0xff);
		$this->sendPacket(0x50, $m->getBuffer()); //entity_metadata
	}

	/** 找一支箭并消耗(副手优先,其次快捷栏/主背包);创造模式不消耗 */
	private function consumeArrow() : bool{
		if($this->gamemode === 1){
			return true;
		}
		$arrowId = JavaBlockMap::blockItemId("arrow");
		if($arrowId === null){
			return false;
		}
		foreach(array_merge([45], range(36, 44), range(9, 35)) as $slot){
			$item = $this->inventory[$slot] ?? null;
			if($item !== null and $item[0] === $arrowId and $item[1] > 0){
				$item[1]--;
				$this->inventory[$slot] = $item[1] > 0 ? $item : null;
				return true;
			}
		}
		return false;
	}

	private function hasArrow() : bool{
		if($this->gamemode === 1){
			return true;
		}
		$arrowId = JavaBlockMap::blockItemId("arrow");
		foreach($this->inventory as $item){
			if($item !== null and $item[0] === $arrowId and $item[1] > 0){
				return true;
			}
		}
		return false;
	}

	/** 扣手持工具耐久(tag.damage),超上限则损坏移除 */
	private function damageHeldTool(int $slot, int $maxDurability){
		if($this->gamemode === 1){
			return;
		}
		$item = $this->inventory[$slot] ?? null;
		if($item === null){
			return;
		}
		$tag = $item[2] ?? [];
		$tag["damage"] = (int)($tag["damage"] ?? 0) + 1;
		if($tag["damage"] >= $maxDurability){
			$this->inventory[$slot] = null;
		}else{
			$item[2] = $tag;
			$this->inventory[$slot] = $item;
		}
	}

	/** 按朝向发射投射物实体到 PE 世界(箭/三叉戟共用) */
	private function launchProjectile(string $entityName, float $speed, $sourceItem = null, $returnCallback = null){
		$level = $this->level();
		if($level === null){
			return null;
		}
		$chunk = $level->getChunk(((int) floor($this->position[0])) >> 4, ((int) floor($this->position[2])) >> 4, true);
		if($chunk === null){
			return null;
		}
		$mx = -sin($this->yaw / 180 * M_PI) * cos($this->pitch / 180 * M_PI);
		$my = -sin($this->pitch / 180 * M_PI);
		$mz = cos($this->yaw / 180 * M_PI) * cos($this->pitch / 180 * M_PI);
		$nbt = new \pocketmine\nbt\tag\CompoundTag("", [
			"Pos" => new \pocketmine\nbt\tag\ListTag("Pos", [
				new \pocketmine\nbt\tag\DoubleTag("", $this->position[0]),
				new \pocketmine\nbt\tag\DoubleTag("", $this->position[1] + 1.62),
				new \pocketmine\nbt\tag\DoubleTag("", $this->position[2]),
			]),
			"Motion" => new \pocketmine\nbt\tag\ListTag("Motion", [
				new \pocketmine\nbt\tag\DoubleTag("", $mx),
				new \pocketmine\nbt\tag\DoubleTag("", $my),
				new \pocketmine\nbt\tag\DoubleTag("", $mz),
			]),
			"Rotation" => new \pocketmine\nbt\tag\ListTag("Rotation", [
				new \pocketmine\nbt\tag\FloatTag("", $this->yaw),
				new \pocketmine\nbt\tag\FloatTag("", $this->pitch),
			]),
		]);
		$entity = \pocketmine\entity\Entity::createEntity($entityName, $chunk, $nbt, null);
		if($entity === null){
			return null;
		}
		$entity->setMotion($entity->getMotion()->multiply($speed));
		if($entity instanceof \pocketmine\entity\Trident){
			$entity->sourceItem = $sourceItem;
			$entity->returnCallback = $returnCallback;
		}
		$entity->spawnToAll();
		return $entity;
	}

	/**
	 * 使用手持物品(use_item):食物/举盾/弓弩三叉戟蓄力。hand 0=主手 1=副手。
	 * 副手食物/火把与主手同等可用(火把放置走 block_place hand=1)。
	 */
	private function handleUseItem(int $hand){
		if($this->dead or ($hand !== 0 and $hand !== 1)){
			return;
		}
		$slot = $this->handSlot($hand);
		$item = $this->inventory[$slot] ?? null;
		if($item === null){
			return;
		}
		$name = JavaBlockMap::itemIdToName($item[0]);
		if($name === null){
			return;
		}
		if($name === "firework_rocket"){
			$this->useFirework($slot, $item);
			return;
		}
		if($name === "ender_pearl"){
			$pearl = $this->launchProjectile("ThrownEnderPearl", 1.5);
			if($pearl !== null){
				$pearl->javaOwner = $this;
				if($this->gamemode !== 1){
					$item[1]--;
					$this->inventory[$slot] = $item[1] > 0 ? $item : null;
					$this->sendInventory();
					$this->broadcastEquipment();
				}
			}
			return;
		}
		//常见食物 -> 饥饿恢复值
		if($name === "shield"){
			if(microtime(true) < $this->shieldCooldownUntil){
				return; //被斧破盾冷却中
			}
			$this->blockingSince = microtime(true);
			$this->blockingHand = $hand;
			$this->broadcastHandActive();
			return;
		}
		if($name === "crossbow" and !empty($item[2]["charged"])){
			//已装填:发射
			$tag = $item[2];
			unset($tag["charged"]);
			if($tag === []){
				unset($item[2]);
			}else{
				$item[2] = $tag;
			}
			$this->inventory[$slot] = $item;
			if($this->consumeArrow()){
				$this->launchProjectile("Arrow", 3.15);
				$this->damageHeldTool($slot, 465);
				$this->playBlockSoundAt($this->position[0], $this->position[1], $this->position[2], "minecraft:item.crossbow.shoot");
			}
			$this->sendInventory();
			$this->broadcastEquipment();
			return;
		}
		if($name === "bow" or $name === "crossbow" or $name === "trident"){
			$this->useStartTime = microtime(true);
			$this->useHand = $hand;
			$this->useItemName = $name;
			$this->broadcastHandActive();
			return;
		}
		static $foods = [
			"apple" => 4, "golden_apple" => 4, "bread" => 5, "porkchop" => 3,
			"cooked_porkchop" => 8, "cod" => 2, "cooked_cod" => 5, "salmon" => 2,
			"cooked_salmon" => 6, "cookie" => 2, "melon_slice" => 2, "carrot" => 3,
			"potato" => 1, "baked_potato" => 5, "beef" => 3, "cooked_beef" => 8,
			"chicken" => 2, "cooked_chicken" => 6, "mutton" => 2, "cooked_mutton" => 6,
			"beetroot" => 1, "beetroot_soup" => 6, "mushroom_stew" => 6,
			"rabbit" => 3, "cooked_rabbit" => 5, "rabbit_stew" => 10, "pumpkin_pie" => 8,
		];
		if(!isset($foods[$name])){
			return;
		}
		$value = $foods[$name];
		if($name === "golden_apple"){
			//金苹果:吸收 I 2 分钟 + 再生 II 5 秒(原版),走效果表真结算
			$this->addCommandEffect(\pocketmine\entity\Effect::getEffect(\pocketmine\entity\Effect::ABSORPTION)->setAmplifier(0)->setDuration(2400));
			$this->addCommandEffect(\pocketmine\entity\Effect::getEffect(\pocketmine\entity\Effect::REGENERATION)->setAmplifier(1)->setDuration(100));
		}
		$this->food = min(20, $this->food + $value);
		$this->saturation = min(20.0, $this->saturation + $value * 0.6);
		$item[1]--;
		$this->inventory[$slot] = $item[1] > 0 ? $item : null;
		$this->sendInventory();
		$this->sendHealth();
		$this->broadcastEquipment();
	}

	/** 末影珍珠落地:传送到落点并扣 5 点生命(原版;创造不扣) */
	public function onEnderPearlLand(float $x, float $y, float $z, $level){
		if($this->dead or $level !== $this->level()){
			return; //切维度/死亡后珍珠失效,防绕过出口门控
		}
		//珍珠在当前世界飞行;落点钳制防虚空/越界
		$y = max(1.0, min(126.0, $y));
		$this->position = [$x, $y, $z];
		$this->fallStartY = null;
		$b = new JavaBinaryStream();
		$b->writeDouble($x);
		$b->writeDouble($y);
		$b->writeDouble($z);
		$b->writeFloat($this->yaw);
		$b->writeFloat($this->pitch);
		$b->writeByte(0);
		$b->writeVarInt(mt_rand(2, 1000000));
		$b->writeBool(false);
		$this->sendPacket(0x39, $b->getBuffer()); //position
		if($this->gamemode !== 1){
			$this->damage(5.0, "被末影珍珠传送摔死了");
		}
	}

	/** 松开使用键(block_dig status 5):放下盾/放箭/弩装填完成/掷三叉戟 */
	private function handleReleaseUseItem(){
		$this->stopBlocking();
		if($this->useStartTime <= 0.0){
			return;
		}
		$duration = microtime(true) - $this->useStartTime;
		$name = $this->useItemName;
		$slot = $this->handSlot($this->useHand);
		$this->useStartTime = 0.0;
		$this->useItemName = "";
		$this->broadcastHandActive();
		$item = $this->inventory[$slot] ?? null;
		if($item === null or JavaBlockMap::itemIdToName($item[0]) !== $name){
			return; //蓄力中换手/物品没了,取消
		}
		if($name === "bow"){
			$p = $duration;
			$f = min((($p ** 2) + $p * 2) / 3, 1) * 2;
			if($f >= 0.1 and $this->consumeArrow()){
				$this->launchProjectile("Arrow", $f);
				$this->damageHeldTool($slot, 385);
				$this->sendInventory();
				$this->broadcastEquipment();
			}
		}elseif($name === "crossbow"){
			if($duration >= 1.25 and $this->hasArrow()){
				$tag = $item[2] ?? [];
				$tag["charged"] = 1;
				$item[2] = $tag;
				$this->inventory[$slot] = $item;
				$this->playBlockSoundAt($this->position[0], $this->position[1], $this->position[2], "minecraft:item.crossbow.loading_end");
				$this->sendInventory();
			}
		}elseif($name === "trident"){
			if($duration >= 0.5){
				$peItem = self::javaToPeItem($item);
				$peItem->setDamage((int)($item[2]["damage"] ?? 0) + 1);
				$self = $this;
				$launched = $this->launchProjectile("Trident", 2.5, $peItem, function($returned) use ($self){
					$java = self::javaItemOf($returned);
					if($java !== null){
						$self->addToInventory($java);
						$self->sendInventory();
						$self->broadcastEquipment();
					}
				});
				if($launched !== null and $this->gamemode !== 1){
					$this->inventory[$slot] = null;
					$this->sendInventory();
					$this->broadcastEquipment();
				}
			}
		}
	}

	/**
	 * 发送当前血量到 Java 客户端(0x55)
	 */
	public function sendHealth(){
		$body = new JavaBinaryStream();
		$body->writeFloat($this->javaHealth);
		$body->writeVarInt($this->food);
		$body->writeFloat($this->saturation);
		$this->sendPacket(0x55, $body->getBuffer());
	}

	/**
	 * 位置变化时同步给 PE 玩家(节流 100ms)
	 */
	private function broadcastPeMove(){
		if($this->peEntityId === 0){
			return;
		}
		$now = microtime(true);
		if($now - $this->lastMoveBroadcast < 0.1){
			return;
		}
		$this->lastMoveBroadcast = $now;
		$pk = new MovePlayerPacket();
		$pk->eid = $this->peEntityId;
		$pk->x = $this->position[0];
		$pk->y = $this->position[1];
		$pk->z = $this->position[2];
		$pk->yaw = $this->yaw;
		$pk->bodyYaw = $this->yaw;
		$pk->pitch = $this->pitch;
		$pk->mode = MovePlayerPacket::MODE_NORMAL;
		$pk->onGround = $this->onGround;
		Server::broadcastPacket($this->peObservers(), $pk); //移动只发同维度 PE
		$this->interface->broadcastJavaMove($this);
	}

	/**
	 * 处理 custom_payload(Plugin Message)
	 *
	 * 1.19.2 的 Forge/Fabric 客户端通过 minecraft:register 注册所有通道,
	 * 然后通过自定义通道(如 yes_steve_model:2_4_0)发送消息。
	 * 我们:
	 *  - minecraft:register: 记录通道,并回送我们支持的通道列表
	 *  - minecraft:unregister: 移除
	 *  - yes_steve_model:*: YSM 握手/模型同步
	 *  - 其他: 忽略(兼容 vanilla 客户端)
	 */
	private function handleCustomPayload(string $channel, string $data){
		Server::getInstance()->getLogger()->debug("[Java] custom_payload from {$this->username}: " . preg_replace("/[^A-Za-z0-9:_\\/-]/", "?", substr($channel, 0, 64)) . " (" . strlen($data) . "B)");

		if($channel === "minecraft:register"){
			// 客户端注册通道列表:VarInt count + string[] 
			$s = new JavaBinaryStream($data);
			try{
				$n = $s->readVarInt();
				if($n < 0 or $n > 128){
					throw new \RuntimeException("register channel count out of range: $n");
				}
				$channels = [];
				for($i = 0; $i < $n; ++$i){
					$channels[] = $s->readString();
				}
				foreach($channels as $ch){
					if(strlen($ch) > 256 or count($this->registeredChannels) >= 256){
						continue;
					}
					if(!isset($this->registeredChannelSet[$ch])){
						$this->registeredChannelSet[$ch] = true;
						$this->registeredChannels[] = $ch;
					}
					if(stripos($ch, "yes_steve_model") !== false){
						$this->ysmClient = true;
						$this->ysmVersion = trim(strrchr($ch, ":") ?: "", ":");
						Server::getInstance()->getLogger()->info("[Java][YSM] detected client version=" . $this->ysmVersion . " channel=$ch");
					}
				}
				// 回送我们支持的通道(让客户端知道服务端支持 YSM)
				$this->sendRegisteredChannels();
			}catch(\Throwable $e){
				Server::getInstance()->getLogger()->debug("[Java] register parse error: " . $e->getMessage());
			}
			return;
		}

		if($channel === "minecraft:unregister"){
			return;
		}

		if(stripos($channel, "yes_steve_model") !== false or stripos($channel, "open_ysm") !== false){
			$this->handleYsmPayload($channel, $data);
			return;
		}

		// vanilla 客户端会发 minecraft:brand (客户端品牌)
		if($channel === "minecraft:brand"){
			Server::getInstance()->getLogger()->info("[Java] client brand: " . trim($data));
			return;
		}
	}

	/**
	 * 回送服务端注册的通道列表
	 */
	private function sendRegisteredChannels(){
		$channels = ["minecraft:brand"];
		if($this->ysmClient){
			$channels[] = "yes_steve_model:2_4_0";
			$channels[] = "yes_steve_model:2_6_0";
		}
		$p = new JavaBinaryStream();
		$p->writeString("minecraft:register");
		$p->writeVarInt(count($channels));
		foreach($channels as $ch){
			$p->writeString($ch);
		}
		$this->sendPacket(0x16, $p->getBuffer()); //custom_payload toClient
	}

	/**
	 * YSM 握手/模型同步处理
	 * 1.19.2 YSM 2.4.1 用 Forge SimpleChannel,discriminator 是 varint 前缀
	 */
	private function handleYsmPayload(string $channel, string $data){
		if(strlen($data) === 0){
			return;
		}
		$s = new JavaBinaryStream($data);
		try{
			$disc = $s->readVarInt();
			$rest = $s->getRemaining();
			Server::getInstance()->getLogger()->info("[Java][YSM] channel=$channel disc=$disc len=" . strlen($rest));
			// discriminator 52 (C2S version check) -> 回 51 (S2C version check)
			if($disc === 52){
				$this->sendYsmPacket($channel, 51, "2.4.0");
			}
		}catch(\Throwable $e){
			Server::getInstance()->getLogger()->debug("[Java][YSM] parse error: " . $e->getMessage());
		}
	}

	/**
	 * 发送 YSM 包 (Forge SimpleChannel 格式: VarInt discriminator + payload)
	 */
	/**
	 * 发送 YSM 包(Forge SimpleChannel 格式: VarInt discriminator + payload)
	 * payload 为字符串时按 writeString(VarInt 长度前缀) 写入
	 */
	private function sendYsmPacket(string $channel, int $disc, string $payload){
		$p = new JavaBinaryStream();
		$p->writeString($channel);
		$p->writeVarInt($disc);
		$p->writeString($payload);
		$this->sendPacket(0x16, $p->getBuffer());
	}

	/**
	 * Java 侧系统聊天(system_chat 0x62):String(chat JSON) + bool isActionBar
	 */
	public function sendSystemChat($text){
		if($text instanceof \pocketmine\event\TextContainer){
			$text = Server::getInstance()->getLanguage()->translateString($text->getText(), $text->getParameters());
		}else{
			$text = (string)$text;
		}
		$body = new JavaBinaryStream();
		$body->writeString(json_encode(["text" => $text], JSON_UNESCAPED_UNICODE));
		$body->writeBool(false);
		$this->sendPacket(0x62, $body->getBuffer());
	}


	/**
	 * 发送表单(Java 降级:可点击聊天文本,clickEvent run_command 回调)。
	 * Simple/Modal 按钮可点击;Custom 的 dropdown/step/toggle 可点击,
	 * input/slider 在聊天输入。回调收到 $this(JavaSession)而非 Player。
	 */
	public function sendForm(Form $form, int $timeout = 120) : int{
		$formId = ++$this->formIdCounter;
		$this->pendingForms[$formId] = ["form" => $form, "expires" => microtime(true) + max(5, $timeout), "step" => 0, "values" => []];
		$this->renderFormChat($formId);
		return $formId;
	}

	public function closeAllForms(){
		$pending = $this->pendingForms;
		$this->pendingForms = [];
		foreach($pending as $entry){
			$entry["form"]->handleResponse($this, null);
		}
	}

	private function sendClickableChat(array $components){
		$body = new JavaBinaryStream();
		$body->writeString(json_encode(["text" => "", "extra" => $components], JSON_UNESCAPED_UNICODE));
		$body->writeBool(false);
		$this->sendPacket(0x62, $body->getBuffer());
	}

	private function formButtonComponent(int $formId, $value, string $text, string $color = "green") : array{
		return ["text" => "[" . $text . "] ", "color" => $color, "clickEvent" => [
			"action" => "run_command", "value" => "/genisysform " . $formId . " " . $value]];
	}

	private function renderFormChat(int $formId){
		$form = $this->pendingForms[$formId]["form"];
		if($form instanceof SimpleForm){
			$this->sendSystemChat("=== " . $form->getTitle() . " ===");
			if($form->getContent() !== "") $this->sendSystemChat($form->getContent());
			$components = [];
			foreach($form->getButtons() as $i => $button){
				$components[] = $this->formButtonComponent($formId, $i, $button["text"]);
			}
			$components[] = $this->formButtonComponent($formId, "cancel", "取消", "red");
			$this->sendClickableChat($components);
		}elseif($form instanceof ModalForm){
			$this->sendSystemChat("=== " . $form->getTitle() . " ===");
			if($form->getContent() !== "") $this->sendSystemChat($form->getContent());
			$this->sendClickableChat([
				$this->formButtonComponent($formId, 1, $form->getButton1()),
				$this->formButtonComponent($formId, 0, $form->getButton2(), "red"),
				$this->formButtonComponent($formId, "cancel", "取消", "gray"),
			]);
		}elseif($form instanceof CustomForm){
			$this->sendSystemChat("=== " . $form->getTitle() . " ===");
			$this->promptCustomElement($formId);
		}
	}

	private function promptCustomElement(int $formId){
		$form = $this->pendingForms[$formId]["form"];
		$elements = $form->getElements();
		$step = $this->pendingForms[$formId]["step"];
		while($step < count($elements) and $elements[$step]["type"] === "label"){
			$this->sendSystemChat($elements[$step]["text"]);
			$this->pendingForms[$formId]["values"][$step] = null;
			++$step;
		}
		$this->pendingForms[$formId]["step"] = $step;
		if($step >= count($elements)){
			$values = $this->pendingForms[$formId]["values"];
			unset($this->pendingForms[$formId]);
			$form->handleResponse($this, $values);
			return;
		}
		$el = $elements[$step];
		$this->sendSystemChat($el["text"]);
		if($el["type"] === "dropdown" or $el["type"] === "step_slider"){
			$options = $el["type"] === "dropdown" ? $el["options"] : $el["steps"];
			$components = [];
			foreach($options as $i => $opt){
				$components[] = $this->formButtonComponent($formId, $i, (string)$opt);
			}
			$components[] = $this->formButtonComponent($formId, "cancel", "取消", "red");
			$this->sendClickableChat($components);
		}elseif($el["type"] === "toggle"){
			$this->sendClickableChat([
				$this->formButtonComponent($formId, 1, "开"),
				$this->formButtonComponent($formId, 0, "关", "red"),
				$this->formButtonComponent($formId, "cancel", "取消", "gray"),
			]);
		}else{
			$this->sendSystemChat($el["type"] === "slider"
				? "在聊天输入数字(" . $el["min"] . "-" . $el["max"] . ",默认" . $el["default"] . "),cancel 取消"
				: "在聊天输入内容(空回车取默认),cancel 取消");
		}
	}

	/** 可点击按钮回调:/genisysform <formId> <value|cancel> */
	private function handleFormClick(string $command){
		$parts = explode(" ", trim($command));
		if(count($parts) !== 3) return;
		$formId = (int)$parts[1];
		if(!isset($this->pendingForms[$formId])) return;
		$form = $this->pendingForms[$formId]["form"];
		if($parts[2] === "cancel"){
			unset($this->pendingForms[$formId]);
			$this->sendSystemChat("[表单] 已取消");
			$form->handleResponse($this, null);
			return;
		}
		$value = (int)$parts[2];
		if($form instanceof SimpleForm){
			if(!isset($form->getButtons()[$value])) return;
			unset($this->pendingForms[$formId]);
			$form->handleResponse($this, $value);
		}elseif($form instanceof ModalForm){
			unset($this->pendingForms[$formId]);
			$form->handleResponse($this, $value === 1);
		}elseif($form instanceof CustomForm){
			$step = $this->pendingForms[$formId]["step"];
			$elements = $form->getElements();
			if(!isset($elements[$step])) return;
			$el = $elements[$step];
			if($el["type"] === "toggle"){
				$this->pendingForms[$formId]["values"][$step] = $value === 1;
			}elseif($el["type"] === "dropdown" or $el["type"] === "step_slider"){
				$options = $el["type"] === "dropdown" ? $el["options"] : $el["steps"];
				if(!isset($options[$value])) return;
				$this->pendingForms[$formId]["values"][$step] = $value;
			}else{
				return;
			}
			$this->pendingForms[$formId]["step"] = $step + 1;
			$this->pendingForms[$formId]["expires"] = microtime(true) + 120;
			$this->promptCustomElement($formId);
		}
	}

	/** CustomForm 的 input/slider 聊天答题;true=已消费 */
	private function handleFormChatAnswer(string $message) : bool{
		if(empty($this->pendingForms)) return false;
		$formId = array_key_first($this->pendingForms);
		$form = $this->pendingForms[$formId]["form"];
		if(!($form instanceof CustomForm)){
			//Simple/Modal 也允许聊天输入数字/cancel
			$answer = trim($message);
			if(strcasecmp($answer, "cancel") === 0){
				unset($this->pendingForms[$formId]);
				$form->handleResponse($this, null);
				return true;
			}
			if(is_numeric($answer)){
				$this->handleFormClick("genisysform " . $formId . " " . ($form instanceof ModalForm ? (int)$answer : (int)$answer - 1));
				return true;
			}
			return false;
		}
		$step = $this->pendingForms[$formId]["step"];
		$elements = $form->getElements();
		if(!isset($elements[$step])) return false;
		if(strcasecmp(trim($message), "cancel") === 0){
			unset($this->pendingForms[$formId]);
			$this->sendSystemChat("[表单] 已取消");
			$form->handleResponse($this, null);
			return true;
		}
		list($valid, $value) = CustomForm::parseChatAnswer($elements[$step], $message);
		if(!$valid){
			$this->sendSystemChat("[表单] 输入无效,请重试(cancel 取消)");
			return true;
		}
		$this->pendingForms[$formId]["values"][$step] = $value;
		$this->pendingForms[$formId]["step"] = $step + 1;
		$this->pendingForms[$formId]["expires"] = microtime(true) + 120;
		$this->promptCustomElement($formId);
		return true;
	}

	/**
	 * 挖掘完成:世界置空 + 双侧广播 + 掉落进物品栏 + ack
	 */
	private function handleDig(int $x, int $y, int $z, int $face, int $sequence){
		$level = $this->level();
		if($level === null or $y < 0 or $y > 127){
			$this->sendDigAck($x, $y, $z, 0, $sequence, false);
			return;
		}
			//与 PE Player::canInteract 同等距离限制(防远程伪造挖块)
			if(!$this->canInteractAt($x, $y, $z)){
				$this->sendDigAck($x, $y, $z, $level->getBlockIdAt($x, $y, $z), $sequence, false);
				return;
			}

		$id = $level->getBlockIdAt($x, $y, $z);
		$meta = $level->getBlockDataAt($x, $y, $z);
		if($id === 0){
			$this->sendDigAck($x, $y, $z, 0, $sequence, true);
			return;
		}

			//优先走 PE 原生破坏链:方块专属 onBreak/掉落/工具耐久/Tile 清理/插件事件
			$handSlot = 36 + $this->heldSlot;
			$handItem = isset($this->inventory[$handSlot]) ? self::javaToPeItem($this->inventory[$handSlot]) : \pocketmine\item\Item::get(0, 0, 0);
			$nativeOk = false;
			$nativeFailed = false;
			try{
				$nativeOk = $level->useBreakOn(new \pocketmine\math\Vector3($x, $y, $z), $handItem, null, true);
			}catch(\Throwable $e){
				$nativeFailed = true;
				Server::getInstance()->getLogger()->debug("[Java] native break fallback: " . $e->getMessage());
			}

			if($nativeOk){

			$javaHand = self::javaItemOf($handItem);
			$this->inventory[$handSlot] = ($javaHand === null or $handItem->getId() === 0) ? null : $javaHand;
			$this->sendInventory();
			$this->sendDigAck($x, $y, $z, 0, $sequence, true);
			$this->playBlockSound($id, $x, $y, $z, "break");
			return;
		}

			if(!$nativeFailed){
				//A normal false result means PE rejected this break; only exceptions use the legacy fallback.
				$this->sendDigAck($x, $y, $z, $id, $sequence, false);
				return;
			}

			//兼容无法由无实体上下文调用的旧方块类,回退到 Java 翻译层直接更新
			$this->applyBlockChange($x, $y, $z, 0, 0);
			$this->sendDigAck($x, $y, $z, 0, $sequence, true);


		$this->playBlockSound($id, $x, $y, $z, "break");
		//挖矿经验:矿物 +3,其余 +1
		static $ores = [14 => 1, 15 => 1, 16 => 1, 21 => 1, 56 => 1, 73 => 1, 129 => 1, 153 => 1];
		$this->addExp(isset($ores[$id]) ? 3 : 1);

		//生成掉落物实体(按原版:挖掉方块后物品掉在地上,需要走近拾取)
		$drop = JavaBlockMap::dropFor($id, $meta);
		if($drop !== null){
			$itemId = JavaBlockMap::blockItemId($drop[0]);
			if($itemId !== null){
				$this->spawnDrop($x + 0.5, $y + 0.25, $z + 0.5, $itemId, $drop[1]);
			}
			Server::getInstance()->getLogger()->debug("[Java] {$this->username} dug {$drop[0]}x{$drop[1]} @ $x,$y,$z");
		}
	}

	/**
	 * 生成掉落物实体(1.19.2 spawn_entity,type=44 item,metadata 8 为 ItemStack)
	 */
	private function spawnDrop(float $x, float $y, float $z, int $itemId, int $count){
		//单一权威:只生成 PE 掉落物实体。Java 侧经 tickPeEntities 同步看到它,
		//走近拾取也走那条链(PE 实体移除后进 Java 背包);PE 玩家同样可拾。
		//此前同时生成 Java 本地掉落 + PE 掉落,两份可分别拾取=复制。
		$level = $this->level();
		$peItem = self::javaToPeItem([$itemId, $count]);
		if($level !== null and $peItem->getId() !== 0){
			try{
				$level->dropItem(new \pocketmine\math\Vector3($x, $y, $z), $peItem, null, 10);
				return;
			}catch(\Throwable $e){
			}
		}
		//PE 无法表示该物品时才退回 Java 本地掉落(单份,无 PE 副本)
		$eid = ++$this->nextDropEid;
		$this->drops[$eid] = [$x, $y, $z, $itemId, $count, microtime(true) + 0.5];
		$p = new JavaBinaryStream();
		$p->writeVarInt($eid);
		$p->writeUUID(md5("Drop:$eid:" . microtime(true)));
		$p->writeVarInt(44); //entity type: item
		$p->writeDouble($x);
		$p->writeDouble($y);
		$p->writeDouble($z);
		$p->writeByte(0); //pitch
		$p->writeByte(0); //yaw
		$p->writeByte(0); //head pitch
		$p->writeVarInt(0); //object data
		$p->writeShort(0); //vel x
		$p->writeShort(0); //vel y
		$p->writeShort(0); //vel z
		$this->sendPacket(0x00, $p->getBuffer()); //spawn_entity
		$m = new JavaBinaryStream();
		$m->writeVarInt($eid);
		$m->writeByte(8);
		$m->writeVarInt(6); //metadata type: slot
		$m->writeBool(true); //present
		$m->writeVarInt($itemId);
		$m->writeByte($count);
		$m->writeByte(0); //optionalNbt: TAG_End = 无 NBT
		$m->writeByte(0xff); //metadata 结束标记
		$this->sendPacket(0x50, $m->getBuffer()); //entity_metadata
	}

	/**
	 * 拾取范围内的掉落物(走到 1.5 格内自动拾取)
	 */
	private function tickDrops(){
		if(count($this->drops) === 0){
			return;
		}
		$nowT = microtime(true);
		foreach($this->drops as $eid => $drop){
			//5 分钟无人拾取:despawn(原版规则),防内存/实体泄漏
			if($nowT - $drop[5] > 300){
				unset($this->drops[$eid]);
				$b = new JavaBinaryStream();
				$b->writeVarInt(1); //count
				$b->writeVarInt($eid);
				$this->sendPacket(0x3b, $b->getBuffer()); //entity_destroy
				continue;
			}
			if($nowT < $drop[5]){
				continue; //拾取延迟未到
			}
			$dx = $drop[0] - $this->position[0];
			$dy = $drop[1] - $this->position[1];
			$dz = $drop[2] - $this->position[2];
			if($dx * $dx + $dy * $dy + $dz * $dz > 2.25){
				continue;
			}
			unset($this->drops[$eid]);
			$this->addToInventory([$drop[3], $drop[4]]);
			//collect:拾取动画 + 销毁实体
			$p = new JavaBinaryStream();
			$p->writeVarInt($eid);
			$p->writeVarInt($this->entityId);
			$p->writeVarInt($drop[4]);
			$this->sendPacket(0x65, $p->getBuffer()); //collect
			$p = new JavaBinaryStream();
			$p->writeVarInt(1);
			$p->writeVarInt($eid);
			$this->sendPacket(0x3b, $p->getBuffer()); //entity_destroy
			$this->sendWindowItemsIfOpen();
		}
	}

	/**
	 * Java 交互点距离校验:沿用 PE 原生 6 格方块交互范围,不允许远程伪造包。
	 */
	private function canInteractAt(int $x, int $y, int $z) : bool{
		$dx = ($x + 0.5) - $this->position[0];
		$dy = ($y + 0.5) - ($this->position[1] + 1.62);
		$dz = ($z + 0.5) - $this->position[2];
		return ($dx * $dx + $dy * $dy + $dz * $dz) <= 36.0;
	}

	/** 记录当前窗口原点(方块坐标或实体 eid),供点击/交易/附魔/铁砧复查与 tick 超距关窗 */
	private function setWindowOrigin(?string $pos, ?int $eid){
		$this->windowOriginPos = $pos;
		$this->windowOriginEid = $eid;
	}

	/**
	 * 窗口仍可用:玩家存活 + 原点方块在交互距离内 / 原点实体存活且在 8 格内。
	 * 背包窗口(0)与无原点窗口恒可用。容器 tile 被挖掉也判失效(关窗走写回退回路径)。
	 */
	private function windowStillValid() : bool{
		if($this->windowId === 0){
			return true;
		}
		if($this->dead){
			return false;
		}
		if($this->windowOriginEid !== null){
			$level = $this->level();
			$entity = $level !== null ? $level->getEntity($this->windowOriginEid) : null;
			if($entity === null or $entity->closed){
				return false;
			}
			if($entity instanceof \pocketmine\entity\Living and !$entity->isAlive()){
				return false;
			}
			$dx = $entity->x - $this->position[0];
			$dy = $entity->y - $this->position[1];
			$dz = $entity->z - $this->position[2];
			return ($dx * $dx + $dy * $dy + $dz * $dz) <= 64.0;
		}
		if($this->windowOriginPos !== null){
			list($x, $y, $z) = array_map("intval", explode(",", $this->windowOriginPos));
			if(!$this->canInteractAt($x, $y, $z)){
				return false;
			}
			//容器窗口:tile 已消失/关闭则失效;功能方块只查距离(载体形态多,不逐一验 id)
			if(in_array($this->windowId, [2, 3, 4, 8], true)){
				$level = $this->level();
				$tile = $level !== null ? $level->getTile(new \pocketmine\math\Vector3($x, $y, $z)) : null;
				if(!($tile instanceof \pocketmine\tile\Container) or $tile->closed){
					return false;
				}
			}
			return true;
		}
		return true;
	}

	/** 复查不通过则关窗(写回/退回走 closeWindow)并返回 false */
	private function requireWindowValid() : bool{
		if($this->windowStillValid()){
			return true;
		}
		$this->closeWindow();
		return false;
	}


	/**
	 * 放置方块:按手持物品;从物品栏扣除
	 */
	private function handlePlace(int $x, int $y, int $z, int $direction, int $sequence, float $fx = 0.5, float $fy = 0.5, float $fz = 0.5, int $hand = 0){
		$level = $this->level();
		if($level === null or $direction < 0 or $direction > 5){
			$this->sendDigAck($x, $y, $z, 0, $sequence, false);
			return;
		}
		//face 偏移(1.19.2 block_place direction):0=-Y 1=+Y 2=-Z 3=+Z 4=-X 5=+X
		static $offsets = [
			0 => [0, -1, 0], 1 => [0, 1, 0], 2 => [0, 0, -1],
			3 => [0, 0, 1], 4 => [-1, 0, 0], 5 => [1, 0, 0],
		];
		$tx = $x + $offsets[$direction][0];
		$ty = $y + $offsets[$direction][1];
		$tz = $z + $offsets[$direction][2];
		if($ty < 0 or $ty > 127){
			$this->sendDigAck($x, $y, $z, 0, $sequence, false);
			return;
		}
			//与 PE Player::canInteract 同等放置距离限制
			if(!$this->canInteractAt($x, $y, $z)){


			$this->sendDigAck($x, $y, $z, $level->getBlockIdAt($x, $y, $z), $sequence, false);
			return;
		}

		//手持物品(主手/副手,副手火把等可放置)
		$slot = $this->handSlot($hand);
		$item = $this->inventory[$slot] ?? null;
		if($item === null){
			$this->sendDigAck($x, $y, $z, $level->getBlockIdAt($x, $y, $z), $sequence, false);
			return;
		}
		$name = JavaBlockMap::itemIdToName($item[0]);
		//末影之眼插框架:不走放置链(player=null不扣眼),自行交互+消耗
		if($name === "ender_eye" and $level->getBlockIdAt($x, $y, $z) === \pocketmine\block\Block::END_PORTAL_FRAME){
			$frame = $level->getBlock(new \pocketmine\math\Vector3($x, $y, $z));
			$nativeItem = self::javaToPeItem($item);
			if($frame->onActivate($nativeItem, null) and $this->gamemode !== 1){
				$item[1]--;
				$this->inventory[$slot] = $item[1] > 0 ? $item : null;
				$this->sendInventory();
				$this->broadcastEquipment();
			}
			$this->sendDigAck($x, $y, $z, $level->getBlockIdAt($x, $y, $z), $sequence, true);
			return;
		}

		if($name === null or JavaBlockMap::blockItemId($name) === null){
			$this->sendDigAck($x, $y, $z, $level->getBlockIdAt($x, $y, $z), $sequence, false);
			return;
		}

		//目标必须是空气或水
		$existing = $level->getBlockIdAt($tx, $ty, $tz);
		if($existing !== 0 and $existing !== 8 and $existing !== 9){
			$this->sendDigAck($x, $y, $z, $level->getBlockIdAt($x, $y, $z), $sequence, false);
			return;
		}

			//优先走 PE 原生放置链:Block::place/BlockPlaceEvent/容器 Tile/物品消耗/专属朝向
			$nativeItem = self::javaToPeItem($item);
			$nativeOk = false;
			$nativeFailed = false;
			if($nativeItem->getId() !== 0){
				try{
					$nativeOk = $level->useItemOn(
						new \pocketmine\math\Vector3($x, $y, $z), $nativeItem, $direction,
						$fx, $fy, $fz, null
					);
				}catch(\Throwable $e){
					$nativeFailed = true;
					Server::getInstance()->getLogger()->debug("[Java] native place fallback: " . $e->getMessage());
				}
			}

			if($nativeOk){


				$javaHand = self::javaItemOf($nativeItem);
				$this->inventory[$slot] = ($javaHand === null or $nativeItem->getId() === 0) ? null : $javaHand;
				$this->sendInventory();
				$this->sendDigAck($x, $y, $z, 0, $sequence, true);
				return;
			}
			if(!$nativeFailed){
				$this->sendDigAck($x, $y, $z, $level->getBlockIdAt($x, $y, $z), $sequence, false);
				return;
			}

			//兼容无法由无实体上下文调用的旧方块类,回退到 Java 状态翻译层
			$stateId = JavaBlockMap::defaultState($name) ?? 0;
			$applied = false;
			foreach(JavaBlockMap::peFromState($stateId, $this->yaw) as $cell){

			list($ox, $oy, $oz, $peId, $peMeta) = $cell;
			$px = $tx + $ox;
			$py = $ty + $oy;
			$pz = $tz + $oz;
			if($py < 0 or $py > 127){
				continue;
			}
			if($ox !== 0 or $oy !== 0 or $oz !== 0){
				$e2 = $level->getBlockIdAt($px, $py, $pz);
				if($e2 !== 0 and $e2 !== 8 and $e2 !== 9){
					continue; //第二格被占,跳过
				}
			}
				$this->applyBlockChange($px, $py, $pz, $peId, $peMeta);
				$applied = true;
				$this->playBlockSound($peId, $px, $py, $pz, "place");
			}
			$this->sendDigAck($x, $y, $z, $applied ? 0 : $level->getBlockIdAt($x, $y, $z), $sequence, $applied); //sequence ack; rejected placement must not consume inventory
			if(!$applied){
				return;
			}

			//扣除数量

		$item[1]--;
		$this->inventory[$slot] = $item[1] > 0 ? $item : null;
		$this->sendInventory($slot);
	}

	/**
	 * 方块变化写回世界:Level::setBlock 自动向 PE 广播;Java 侧补 block_change
	 */
	private function applyBlockChange(int $x, int $y, int $z, int $peId, int $peMeta){
		$level = $this->level();
		if($level !== null){
			++$this->blockSyncLock; //onBlockChanged 回环保护
			$level->setBlock(new \pocketmine\math\Vector3($x, $y, $z), \pocketmine\block\Block::get($peId, $peMeta), false, true);
		}

		$nb = self::makeLevelNeighborLookup($level, $x, $y, $z);
		$state = JavaBlockMap::toJava($peId, $peMeta, $nb);
		$body = new JavaBinaryStream();
		$body->writePosition($x, $y, $z);
		$body->writeVarInt($state);
		$this->sendPacket(0x09, $body->getBuffer()); //block_change
	}

	/**
	 * 基于 Level 的邻居查询闭包(绝对坐标 + 偏移);只查已加载区块,未加载返回 null
	 */
	private static function makeLevelNeighborLookup($level, int $x, int $y, int $z) : ?callable{
		if($level === null){
			return null;
		}
		return function(int $dx, int $dy, int $dz) use ($level, $x, $y, $z) : ?array{
			$wx = $x + $dx;
			$wy = $y + $dy;
			$wz = $z + $dz;
			if($wy < 0 or $wy > 127){
				return null;
			}
			if(!$level->isChunkLoaded($wx >> 4, $wz >> 4)){
				return null; //未加载不触发生成
			}
			return [$level->getBlockIdAt($wx, $wy, $wz), $level->getBlockDataAt($wx, $wy, $wz)];
		};
	}

	/**
	 * acknowledge_player_digging (0x05):1.19.2 仅 sequenceId 一个字段
	 */
	private function sendDigAck(int $x, int $y, int $z, int $state, int $sequence, bool $successful){
		$body = new JavaBinaryStream();
		$body->writeVarInt($sequence);
		$this->sendPacket(0x05, $body->getBuffer());
	}

	/**
	 * 拾取物品进物品栏并同步该槽
	 */
	private function pickUp(string $javaName, int $count){
		$itemId = JavaBlockMap::blockItemId($javaName);
		if($itemId === null or $count <= 0){
			return;
		}
		$this->addToInventory([$itemId, $count]);
	}

	/**
	 * 读取 slot:present bool + itemId VarInt + count byte + optionalNbt(TAG_End)
	 * @return int[]|null [itemId, count]
	 */
	private function readSlot(JavaBinaryStream $s) : ?array{
		if(!$s->readBool()){
			return null;
		}
		$id = $s->readVarInt();
		$count = $s->readByte();
		$tag = $s->readUByte();
		if($tag !== 0){
			$this->skipNbt($s, $tag);
		}
		return [$id, $count];
	}

	/**
	 * 跳过 NBT payload(只保留物品 id/count,不解析内容)
	 */
	private function skipNbt(JavaBinaryStream $s, int $type, int $depth = 0){
		if($depth > 64){
			throw new \RuntimeException("NBT nesting too deep");
		}
		switch($type){
			case 1: $s->get(1); break;
			case 2: $s->get(2); break;
			case 3: case 5: $s->get(4); break;
			case 4: case 6: $s->get(8); break;
			case 7:
				$len = $s->readInt();
				if($len < 0) throw new \RuntimeException("Negative NBT byte array length");
				$s->get($len);
				break;
			case 8: $s->get($s->readUShort()); break;
			case 9:
				$elem = $s->readUByte();
				$len = $s->readInt();
				if($len < 0) throw new \RuntimeException("Negative NBT list length");
				for($i = 0; $i < $len; ++$i){
					$this->skipNbt($s, $elem, $depth + 1);
				}
				break;
			case 10:
				while(true){
					$t = $s->readUByte();
					if($t === 0){
						break;
					}
					$s->get($s->readUShort()); //name
					$this->skipNbt($s, $t, $depth + 1);
				}
				break;
			case 11:
				$len = $s->readInt();
				if($len < 0) throw new \RuntimeException("Negative NBT int array length");
				$s->get(4 * $len);
				break;
			case 12:
				$len = $s->readInt();
				if($len < 0) throw new \RuntimeException("Negative NBT long array length");
				$s->get(8 * $len);
				break;
			default: throw new \RuntimeException("Unknown NBT tag $type");
		}
	}

	private function windowSlotCount() : int{
		if($this->windowId === 2){
			return 39; //熔炉 3 + 36
		}
		if($this->windowId === 3){
			//单箱 27(generic_9x3)/双箱 54(generic_9x6) + 36 背包
			return ($this->chestGrid !== null and count($this->chestGrid) === 54) ? 90 : 63;
		}
		if($this->windowId === 4){
			return 41; //酿造台 5 + 36
		}
		if($this->windowId === 5){
			return 38; //附魔台 2 + 36
		}
		if($this->windowId === 6){
			return 39; //铁砧 3(含输出) + 36
		}
		if($this->windowId === 7){
			return 39; //商人 2 付款 + 1 结果 + 36
		}
		if($this->windowId === 8){
			return $this->genericSlots + 36; //通用容器(漏斗5/发射器9/驴箱27) + 36
		}
		$caps = [13 => 2, 14 => 3, 15 => 3, 16 => 1, 17 => 1]; //切石机/织布机/制图台/讲台/信标(集成裁决:避让漏斗8)
		if(isset($caps[$this->windowId])){
			return $caps[$this->windowId] + 36;
		}
		return 46;
	}

	/**
	 * Java 窗口槽位 -> 内部物品
	 */
	private function getWindowSlot(int $slot) : ?array{
		if($this->windowId === 8){
			if($slot < $this->genericSlots){
				return $this->genericGrid[$slot] ?? null;
			}
			$s2 = $slot - $this->genericSlots;
			if($s2 < 27){
				return $this->inventory[9 + $s2] ?? null;
			}
			if($s2 < 36){
				return $this->inventory[36 + ($s2 - 27)] ?? null;
			}
			return null;
		}
		if($this->windowId === 7){
			if($slot === 0 or $slot === 1){
				return $this->tempSlots[7][$slot] ?? null;
			}
			if($slot === 2){
				return $this->merchantResult();
			}
			$s2 = $slot - 3;
			if($s2 < 27){
				return $this->inventory[9 + $s2] ?? null;
			}
			if($s2 < 36){
				return $this->inventory[36 + ($s2 - 27)] ?? null;
			}
			return null;
		}
		if($this->windowId === 3){
			//容器 27(单箱)/54(双箱),其后主背包/快捷栏
			$n = count($this->chestGrid ?? []);
			if($slot < $n){
				return $this->chestGrid[$slot] ?? null;
			}
			$s2 = $slot - $n;
			if($s2 < 27){
				return $this->inventory[9 + $s2] ?? null;
			}
			if($s2 < 36){
				return $this->inventory[36 + ($s2 - 27)] ?? null;
			}
			return null;
		}
		if($this->windowId === 4){
			//酿造台:0-2 药水瓶 3 燃料 4 材料
			if($slot <= 4){
				return $this->tempSlots[4][$slot] ?? null;
			}
			$s2 = $slot - 5;
			if($s2 < 27){
				return $this->inventory[9 + $s2] ?? null;
			}
			if($s2 < 36){
				return $this->inventory[36 + ($s2 - 27)] ?? null;
			}
			return null;
		}
		if($this->windowId === 5 or $this->windowId === 6){
			//附魔台(0 物品 1 青金石)/铁砧(0 输入 1 材料 2 输出只读)
			$cap = 2; //0=物品 1=材料(铁砧输出槽 2 只读不记)
			if($slot < $cap){
				return $this->tempSlots[$this->windowId][$slot] ?? null;
			}
		if($this->windowId === 6 and $slot === 2){
				return null; //铁砧输出槽恒空
			}
			$s2 = $slot - ($this->windowId === 6 ? 3 : 2);
			if($s2 < 27){
				return $this->inventory[9 + $s2] ?? null;
			}
			if($s2 < 36){
				return $this->inventory[36 + ($s2 - 27)] ?? null;
			}
			return null;
		}
		if($this->windowId >= 13 and $this->windowId <= 17){
			$caps = [13 => 2, 14 => 3, 15 => 3, 16 => 1, 17 => 1];
			$cap = $caps[$this->windowId];
			if($slot < $cap){
				return $this->tempSlots[$this->windowId][$slot] ?? null;
			}
			$s2 = $slot - $cap;
			if($s2 < 27){
				return $this->inventory[9 + $s2] ?? null;
			}
			if($s2 < 36){
				return $this->inventory[36 + ($s2 - 27)] ?? null;
			}
			return null;
		}
		if($this->windowId === 2){
			$state = $this->furnacePos !== null ? ($this->furnaces[$this->furnacePos] ?? null) : null;
			if($state === null){
				return null;
			}
			if($slot === 0) return $state["input"];
			if($slot === 1) return $state["fuel"];
			if($slot === 2) return $state["output"];
			if($slot >= 3 && $slot <= 29) return $this->inventory[9 + ($slot - 3)] ?? null;
			if($slot >= 30 && $slot <= 38) return $this->inventory[36 + ($slot - 30)] ?? null;
			return null;
		}
		if($this->windowId === 1){
			if($slot === 0){
				return $this->craftResult;
			}
			if($slot >= 1 && $slot <= 9){
				return $this->craftGrid[$slot - 1] ?? null;
			}
			if($slot >= 10 && $slot <= 36){
				return $this->inventory[9 + ($slot - 10)] ?? null;
			}
			if($slot >= 37 && $slot <= 45){
				return $this->inventory[36 + ($slot - 37)] ?? null;
			}
		}else{
			if($slot === 0){
				return $this->craftResult;
			}
			if($slot >= 1 && $slot <= 4){
				return $this->craftGrid[$slot - 1] ?? null;
			}
			if($slot >= 5 && $slot <= 45){
				//5-8 盔甲,9-35 主背包,36-44 快捷栏,45 副手(与 inventory 下标一致)
				return $this->inventory[$slot] ?? null;
			}
		}
		return null;
	}

	private function setWindowSlot(int $slot, ?array $item){
		if($slot < 0){
			return;
		}
		if($this->windowId === 8){
			if($slot < $this->genericSlots){
				if($this->genericGrid !== null){
					$this->genericGrid[$slot] = $item;
				}
				return;
			}
			$s2 = $slot - $this->genericSlots;
			if($s2 >= 0 and $s2 < 27){
				$this->inventory[9 + $s2] = $item;
			}elseif($s2 >= 27 and $s2 < 36){
				$this->inventory[36 + ($s2 - 27)] = $item;
			}
			return;
		}
		if($this->windowId === 7){
			if($slot === 0 or $slot === 1){
				if(!isset($this->tempSlots[7])){
					$this->tempSlots[7] = [];
				}
				$this->tempSlots[7][$slot] = $item;
				return;
			}
			if($slot === 2){
				return; //结果槽只读,点击成交走 handleWindowClick 特判
			}
			$s2 = $slot - 3;
			if($s2 >= 0 and $s2 < 27){
				$this->inventory[9 + $s2] = $item;
			}elseif($s2 >= 27 and $s2 < 36){
				$this->inventory[36 + ($s2 - 27)] = $item;
			}
			return;
		}
		if($this->windowId === 4){
			if($slot >= 0 and $slot <= 4){
				if(!isset($this->tempSlots[4])){
					$this->tempSlots[4] = [];
				}
				$this->tempSlots[4][$slot] = $item;
				return;
			}
			//背包区必须与 getWindowSlot 对称写回,否则拿起物品时槽位不清=复制
			$s2 = $slot - 5;
			if($s2 >= 0 and $s2 < 27){
				$this->inventory[9 + $s2] = $item;
			}elseif($s2 >= 27 and $s2 < 36){
				$this->inventory[36 + ($s2 - 27)] = $item;
			}
			return;
		}
		if($this->windowId === 5 or $this->windowId === 6){
			$cap = 2;
			if($slot >= 0 and $slot < $cap){
				if(!isset($this->tempSlots[$this->windowId])){
					$this->tempSlots[$this->windowId] = [];
				}
				$this->tempSlots[$this->windowId][$slot] = $item;
				return;
			}
			if($this->windowId === 6 and $slot === 2){
				return; //铁砧输出槽只读
			}
			$s2 = $slot - ($this->windowId === 6 ? 3 : 2);
			if($s2 >= 0 and $s2 < 27){
				$this->inventory[9 + $s2] = $item;
			}elseif($s2 >= 27 and $s2 < 36){
				$this->inventory[36 + ($s2 - 27)] = $item;
			}
			return;
		}
		if($this->windowId >= 13 and $this->windowId <= 17){
			$caps = [13 => 2, 14 => 3, 15 => 3, 16 => 1, 17 => 1];
			$cap = $caps[$this->windowId];
			if($slot >= 0 and $slot < $cap){
				if(!isset($this->tempSlots[$this->windowId])){
					$this->tempSlots[$this->windowId] = [];
				}
				$this->tempSlots[$this->windowId][$slot] = $item;
				$this->refreshFunctionalOutput();
				return;
			}
			$s2 = $slot - $cap;
			if($s2 >= 0 and $s2 < 27){
				$this->inventory[9 + $s2] = $item;
			}elseif($s2 >= 27 and $s2 < 36){
				$this->inventory[36 + ($s2 - 27)] = $item;
			}
			return;
		}
		if($this->windowId === 3){
			if($this->chestGrid === null){
				return;
			}
			//与 getWindowSlot 对称:容器格数由 chestGrid 实际大小决定(单箱 27/双箱 54)
			$n = count($this->chestGrid);
			if($slot < $n){
				$this->chestGrid[$slot] = $item;
				return;
			}
			$s2 = $slot - $n;
			if($s2 < 27){
				$this->inventory[9 + $s2] = $item;
			}elseif($s2 < 36){
				$this->inventory[36 + ($s2 - 27)] = $item;
			}
			return;
		}
		if($this->windowId === 2){
			if($this->furnacePos === null or !isset($this->furnaces[$this->furnacePos])){
				return;
			}
			$state = &$this->furnaces[$this->furnacePos];
			if($slot === 0) $state["input"] = $item;
			elseif($slot === 1) $state["fuel"] = $item;
			elseif($slot === 2) $state["output"] = $item;
			elseif($slot >= 3 && $slot <= 29) $this->inventory[9 + ($slot - 3)] = $item;
			elseif($slot >= 30 && $slot <= 38) $this->inventory[36 + ($slot - 30)] = $item;
			return;
		}
		if($slot === 0){
			return; //结果槽由合成表重算
		}
		if($this->windowId === 1){
			if($slot >= 1 && $slot <= 9){
				$this->craftGrid[$slot - 1] = $item;
			}elseif($slot >= 10 && $slot <= 36){
				$this->inventory[9 + ($slot - 10)] = $item;
			}elseif($slot >= 37 && $slot <= 45){
				$this->inventory[36 + ($slot - 37)] = $item;
			}
		}else{
			if($slot >= 1 && $slot <= 4){
				$this->craftGrid[$slot - 1] = $item;
			}elseif($slot >= 5 && $slot <= 45){
				$this->inventory[$slot] = $item;
			}
		}
	}

	/**
	 * 发送当前窗口全部槽位(window_items 0x11)
	 */
	private function sendWindowItems(){
		if($this->windowId === 5){
			$this->refreshEnchantOffers();
		}
		$body = new JavaBinaryStream();
		$body->writeUByte($this->windowId);
		$body->writeVarInt($this->windowStateId);
		$body->writeVarInt($this->windowSlotCount());
		for($i = 0; $i < $this->windowSlotCount(); ++$i){
			$this->writeSlot($body, $this->getWindowSlot($i));
		}
		$this->writeSlot($body, $this->carriedItem);
		$this->sendPacket(0x11, $body->getBuffer());
		if($this->windowId === 5){
			$this->sendEnchantProperties();
		}
	}

	/**
	 * 容器占用锁(Java 会话间):同一坐标同时只允许一个 Java 会话打开,
	 * 防双人同开一箱各拿一份快照。PE 玩家不受此锁约束(见 mergeContainerSave)。
	 */
	/** PE 端开容器前查询:Java 会话占用中则拒绝,防跨协议快照复制 */
	public static function isContainerLockedByJava(int $x, int $y, int $z) : bool{
		return isset(self::$containerLocks["$x,$y,$z"]);
	}

	private function acquireContainerLock(string $pos) : bool{
		if(isset(self::$containerLocks[$pos]) and self::$containerLocks[$pos] !== $this->sessionId){
			return false;
		}
		self::$containerLocks[$pos] = $this->sessionId;
		return true;
	}

	private function releaseContainerLock(?string $pos){
		if($pos !== null and isset(self::$containerLocks[$pos]) and self::$containerLocks[$pos] === $this->sessionId){
			unset(self::$containerLocks[$pos]);
		}
	}

	private function releaseAllContainerLocks(){
		foreach(self::$entityStorageLocks as $eid => $owner){
			if($owner === $this->sessionId){
				unset(self::$entityStorageLocks[$eid]);
			}
		}
		foreach(self::$containerLocks as $pos => $owner){
			if($owner === $this->sessionId){
				unset(self::$containerLocks[$pos]);
			}
		}
	}

	/** 两个 Java 槽位 [itemId,count,tag?] 是否等价 */
	private static function sameJavaSlot($a, $b) : bool{
		if($a === null or $b === null){
			return $a === $b;
		}
		if((int)$a[0] !== (int)$b[0] or (int)$a[1] !== (int)$b[1]){
			return false;
		}
		return json_encode($a[2] ?? null) === json_encode($b[2] ?? null);
	}

	/**
	 * 容器快照合并写回(箱子/酿造台共用):逐格 diff,只写本会话改过的格子。
	 * - 未改格子不触碰 tile:不可翻译物品、>64 堆叠、PE 玩家期间放入的物品都不会被抹掉;
	 * - 本会话改过且 tile 仍是开窗快照:正常写回;
	 * - 双方都改过同一格:tile 现值优先(不覆盖),本会话放入的物品退回背包;
	 *   本会话已取走的物品无法可靠追回(可能已消耗/放置),属残留风险。
	 * $tiles 为 PE tile 数组(双箱两个),每 tile 27 格与 $grid 顺序对应;
	 * 酿造台传 PE 槽位序单 tile 且 $slotsPerTile=4(Java 序由调用方翻译)。
	 * 写回失败(setItem 拒绝/翻译成 AIR/异常/tile 库存不可达)时本会话放入物
	 * 退回背包不蒸发;返回退回格子数。
	 */
	private function mergeContainerSave(array $grid, ?array $snapshot, array $tiles, int $slotsPerTile) : int{
		$refunded = 0;
		foreach($tiles as $ti => $t){
			try{
				$inv = method_exists($t, "getRealInventory") ? $t->getRealInventory() : $t->getInventory();
			}catch(\Throwable $e){
				$inv = null;
			}
			if($inv === null){
				//整 tile 不可达:本会话改动过的格子全部退回
				for($i = 0; $i < $slotsPerTile; ++$i){
					$idx = $ti * $slotsPerTile + $i;
					$slot = $grid[$idx] ?? null;
					$snap = $snapshot !== null ? ($snapshot[$idx] ?? null) : null;
					if($slot !== null and ($snapshot === null or !self::sameJavaSlot($slot, $snap))){
						$this->addToInventory($slot);
						++$refunded;
					}
				}
				continue;
			}
			for($i = 0; $i < $slotsPerTile; ++$i){
				$idx = $ti * $slotsPerTile + $i;
				$slot = $grid[$idx] ?? null;
				$snap = $snapshot !== null ? ($snapshot[$idx] ?? null) : null;
				if($snapshot !== null and self::sameJavaSlot($slot, $snap)){
					continue; //本会话未改:不触碰,保留 tile 现值
				}
				try{
					$currentPe = $inv->getItem($i);
					$currentJava = ($currentPe !== null and $currentPe->getId() !== 0 and $currentPe->getCount() > 0)
						? self::javaItemOf($currentPe) : null;
					$tileOccupied = $currentPe !== null and $currentPe->getId() !== 0 and $currentPe->getCount() > 0;
					//tile 现值与快照不一致 = 外部改过(含不可翻译物品占位)
					$externalChanged = $tileOccupied !== ($snap !== null)
						or ($tileOccupied and $currentJava === null)
						or !self::sameJavaSlot($currentJava, $snap);
					if($externalChanged and !self::sameJavaSlot($slot, $currentJava)){
						if($slot !== null){
							$this->addToInventory($slot); //放入的物品退回,不覆盖 tile
						}
						continue;
					}
					$peItem = $slot !== null ? self::javaToPeItem($slot) : \pocketmine\item\Item::get(0, 0, 0);
					if($slot !== null and $peItem->getId() === 0){
						$this->addToInventory($slot); //不可翻译:退回,不写 AIR 蒸发
						++$refunded;
						continue;
					}
					if($inv->setItem($i, $peItem) === false){
						if($slot !== null){
							$this->addToInventory($slot); //写回被拒:退回
							++$refunded;
						}
					}
				}catch(\Throwable $e){
					if($slot !== null){
						$this->addToInventory($slot);
						++$refunded;
					}
				}
			}
		}
		return $refunded;
	}

	/**
	 * 通用容器窗口(windowId=8):漏斗(menu 15,5格)/发射器·投掷器(menu 6 generic_3x3,9格)/
	 * 其他 Container tile(generic_9x3)。漏斗 tile 由红石包提供(基线无 Hopper 类),
	 * 按类名/方块 id 154 识别,合并后自动接上;发射器/投掷器基线 tile 直接可用。
	 */
	/**
	 * PE 玩家正打开该容器时 Java 不得再开:双端快照各取一份会复制。
	 * 双箱 PE viewer 挂在 DoubleChestInventory(getInventory)上,只查单半
	 * getRealInventory 会漏;本半与配对半的两种库存都查。
	 */
	private static function hasPeViewer($tile) : bool{
		try{
			$tiles = [$tile];
			if($tile instanceof \pocketmine\tile\Chest and $tile->isPaired()){
				$pair = $tile->getPair();
				if($pair !== null){
					$tiles[] = $pair;
				}
			}
			foreach($tiles as $t){
				foreach(["getInventory", "getRealInventory"] as $method){
					if(method_exists($t, $method)){
						$inv = $t->$method();
						if($inv !== null and count($inv->getViewers()) > 0){
							return true;
						}
					}
				}
			}
			return false;
		}catch(\Throwable $e){
			return false;
		}
	}

	private function openGenericTile(int $x, int $y, int $z) : bool{
		$level = $this->level();
		if($level === null or !$this->canInteractAt($x, $y, $z)){
			return false;
		}
		$tile = $level->getTile(new \pocketmine\math\Vector3($x, $y, $z));
		if(!($tile instanceof \pocketmine\tile\Container) or $tile->closed or self::hasPeViewer($tile)){
			return false;
		}
		$pos = "$x,$y,$z";
		if(isset(self::$containerLocks[$pos]) and self::$containerLocks[$pos] !== $this->sessionId){
			return false;
		}
		$class = get_class($tile);
		$blockId = $level->getBlockIdAt($x, $y, $z);
		if($blockId === 154 or stripos($class, "Hopper") !== false){
			$slots = 5; $menu = 15; $title = "Hopper";
		}elseif($tile instanceof \pocketmine\tile\Dispenser){
			$slots = 9; $menu = 6; $title = "Dispenser";
		}elseif($tile instanceof \pocketmine\tile\Dropper){
			$slots = 9; $menu = 6; $title = "Dropper";
		}else{
			$slots = min(27, max(1, (int)$tile->getSize())); $menu = 2; $title = "Container";
		}
		$this->closeWindow();
		if(!$this->acquireContainerLock($pos)){
			return false;
		}
		$this->genericGrid = array_fill(0, $slots, null);
		try{
			$inv = method_exists($tile, "getRealInventory") ? $tile->getRealInventory() : $tile->getInventory();
			foreach($inv->getContents() as $slot => $item){
				if((int)$slot < $slots){
					$this->genericGrid[(int)$slot] = self::javaItemOf($item);
				}
			}
		}catch(\Throwable $e){
		}
		$this->genericSnapshot = $this->genericGrid;
		$this->genericPos = $pos;
		$this->genericEntityEid = null;
		$this->genericSlots = $slots;
		$this->windowId = 8;
		$this->setWindowOrigin($pos, null);
		$this->carriedItem = null;
		++$this->windowStateId;
		$p = new JavaBinaryStream();
		$p->writeVarInt(8);
		$p->writeVarInt($menu);
		$p->writeString(json_encode(["text" => $title], JSON_UNESCAPED_UNICODE));
		$this->sendPacket(0x2d, $p->getBuffer()); //open_window
		$this->sendWindowItems();
		return true;
	}

	/**
	 * 驴/骡箱子存储(windowId=8,generic_9x3 27格):内容存实体 namedtag 的
	 * JavaChestItems JSON(Java 槽位格式),随实体存档持久化;实体若自带
	 * getChestInventory()/getInventory()(合并后驴骡实现)则优先走其库存。
	 * PE 端:同数据在 namedtag,PE 玩家右键路径由实体包接入时读同一键。
	 */
	private function openEntityStorage($entity) : bool{
		//只限驴/骡且已挂箱:马/羊驼无箱子存储,开窗即凭空多出 27 格
		if(!($entity instanceof \pocketmine\entity\Donkey or $entity instanceof \pocketmine\entity\Mule)){
			return false;
		}
		if($entity->closed or !$entity->isAlive()){
			return false;
		}
		if(!$entity->isChested()){
			$this->sendSystemChat("先手持箱子右键给它挂上箱子");
			return false;
		}
		$eid = $entity->getId();
		if(isset(self::$entityStorageLocks[$eid]) and self::$entityStorageLocks[$eid] !== $this->sessionId){
			return false; //已被其他 Java 会话打开,防双快照覆盖/复制
		}
		$this->closeWindow();
		self::$entityStorageLocks[$eid] = $this->sessionId;
		//驴/骡箱同时纳入容器锁:双人同开各取同一物品是复制链;
		//两把锁分别在 saveGeneric finally 与 closeWindow 释放。
		if(!$this->acquireContainerLock("entity:" . $eid)){
			unset(self::$entityStorageLocks[$eid]);
			return false;
		}
		$slots = 27;
		$this->genericGrid = $this->readEntityStorageGrid($entity, $slots);
		$this->genericSnapshot = $this->genericGrid;
		$this->genericPos = null;
		$this->genericEntityEid = $eid;
		$this->genericSlots = $slots;
		$this->windowId = 8;
		$this->setWindowOrigin(null, $eid);
		$this->carriedItem = null;
		++$this->windowStateId;
		$p = new JavaBinaryStream();
		$p->writeVarInt(8);
		$p->writeVarInt(2); //generic_9x3
		$p->writeString(json_encode(["text" => "Chest"], JSON_UNESCAPED_UNICODE));
		$this->sendPacket(0x2d, $p->getBuffer());
		$this->sendWindowItems();
		return true;
	}

	/** 读实体存储现值(Java 槽位数组):自带库存优先,否则 namedtag JavaChestItems */
	private function readEntityStorageGrid($entity, int $slots) : array{
		$grid = array_fill(0, $slots, null);
		$inv = null;
		try{
			if(method_exists($entity, "getChestInventory")){
				$inv = $entity->getChestInventory();
			}
		}catch(\Throwable $e){
		}
		if($inv !== null){
			try{
				foreach($inv->getContents() as $slot => $item){
					if((int)$slot < $slots){
						$grid[(int)$slot] = self::javaItemOf($item);
					}
				}
			}catch(\Throwable $e){
			}
			return $grid;
		}
		try{
			$raw = $entity->namedtag["JavaChestItems"] ?? null;
			$data = $raw !== null ? json_decode((string)$raw, true) : null;
			if(is_array($data)){
				foreach($data as $slot => $item){
					if((int)$slot < $slots and is_array($item)){
						$grid[(int)$slot] = self::sanitizeSavedSlot($item);
					}
				}
			}
		}catch(\Throwable $e){
		}
		return $grid;
	}

	private function saveGeneric(){
		if($this->genericGrid === null){
			return;
		}
		$grid = $this->genericGrid;
		$snapshot = $this->genericSnapshot;
		$pos = $this->genericPos;
		$eid = $this->genericEntityEid;
		$slots = $this->genericSlots;
		$this->genericGrid = null;
		$this->genericSnapshot = null;
		$this->genericPos = null;
		$this->genericEntityEid = null;
		$this->genericSlots = 0;
		$level = $this->level();
		if($pos !== null){
			list($x, $y, $z) = explode(",", $pos);
			$tile = $level !== null ? $level->getTile(new \pocketmine\math\Vector3((int)$x, (int)$y, (int)$z)) : null;
			if($tile instanceof \pocketmine\tile\Container and !$tile->closed){
				$this->mergeContainerSave($grid, $snapshot, [$tile], $slots);
			}else{
				foreach($grid as $idx => $slot){
					if($slot !== null and ($snapshot === null or !self::sameJavaSlot($slot, $snapshot[$idx] ?? null))){
						$this->addToInventory($slot);
					}
				}
			}
			$this->releaseContainerLock($pos);
			return;
		}
		if($eid !== null){
			//逐格 merge 写回(旧实现整表覆盖 namedtag,双人/外部改动被抹掉或复制)
			try{
				$entity = $level !== null ? $level->getEntity($eid) : null;
				if($entity !== null and !$entity->closed and $entity->isAlive()){
					$current = $this->readEntityStorageGrid($entity, $slots);
					$inv = null;
					try{
						if(method_exists($entity, "getChestInventory")){
							$inv = $entity->getChestInventory();
						}
					}catch(\Throwable $e){
					}
					$merged = $current;
					for($i = 0; $i < $slots; ++$i){
						$slot = $grid[$i] ?? null;
						$snap = $snapshot !== null ? ($snapshot[$i] ?? null) : null;
						if($snapshot !== null and self::sameJavaSlot($slot, $snap)){
							continue; //本会话未改:保留现值
						}
						if(!self::sameJavaSlot($current[$i] ?? null, $snap)
							and !self::sameJavaSlot($slot, $current[$i] ?? null)){
							//双方都改同一格:现值优先,本会话放入物退回
							if($slot !== null){
								$this->addToInventory($slot);
							}
							continue;
						}
						if($inv !== null){
							$peItem = $slot !== null ? self::javaToPeItem($slot) : \pocketmine\item\Item::get(0, 0, 0);
							if($slot !== null and $peItem->getId() === 0){
								$this->addToInventory($slot);
								continue;
							}
							if($inv->setItem($i, $peItem) === false and $slot !== null){
								$this->addToInventory($slot);
								continue;
							}
							$merged[$i] = $slot;
						}else{
							$merged[$i] = $slot;
						}
					}
					if($inv === null){
						try{
							$entity->namedtag->JavaChestItems = new \pocketmine\nbt\tag\StringTag("JavaChestItems", json_encode($merged));
						}catch(\Throwable $e){
							for($i = 0; $i < $slots; ++$i){
								$slot = $grid[$i] ?? null;
								$snap = $snapshot !== null ? ($snapshot[$i] ?? null) : null;
								if($slot !== null and ($snapshot === null or !self::sameJavaSlot($slot, $snap))){
									$this->addToInventory($slot); //写 namedtag 失败:改动格退回
								}
							}
						}
					}
				}else{
					//实体已消失/死亡:只退回本会话改动格,未改格随死亡掉落走,防复制
					foreach($grid as $idx => $slot){
						if($slot !== null and ($snapshot === null or !self::sameJavaSlot($slot, $snapshot[$idx] ?? null))){
							$this->addToInventory($slot);
						}
					}
				}
			}finally{
				if(isset(self::$entityStorageLocks[$eid]) and self::$entityStorageLocks[$eid] === $this->sessionId){
					unset(self::$entityStorageLocks[$eid]);
				}
			}
		}
	}

	/** 流浪商人小交易表:[付款名,付款数,结果名,结果数,maxUses] 绿宝石为货币 */
	private static function wanderingTrades() : array{
		return [
			["emerald", 1, "wheat_seeds", 8, 12],
			["emerald", 1, "sugar_cane", 8, 8],
			["emerald", 1, "kelp", 6, 12],
			["emerald", 2, "oak_sapling", 1, 8],
			["emerald", 3, "glowstone", 1, 6],
			["emerald", 5, "nautilus_shell", 1, 4],
			["emerald", 1, "red_sand", 4, 8],
			["emerald", 2, "podzol", 3, 6],
		];
	}

	private function wanderingResult() : ?array{
		if($this->merchantTrades === null){
			return null;
		}
		$trade = $this->merchantTrades[$this->merchantSelected] ?? null;
		if($trade === null or ($trade[5] ?? 0) >= $trade[4]){
			return null;
		}
		$pay = $this->tempSlots[7][0] ?? null;
		$payId = JavaBlockMap::blockItemId($trade[0]);
		if($pay === null or $payId === null or $pay[0] !== $payId or $pay[1] < $trade[1]){
			return null;
		}
		$outId = JavaBlockMap::blockItemId($trade[2]);
		return $outId === null ? null : [$outId, $trade[3]];
	}

	private function sendWanderingTradeList(){
		if($this->merchantTrades === null){
			return;
		}
		$b = new JavaBinaryStream();
		$b->writeVarInt(7); //windowId
		$b->writeByte(count($this->merchantTrades));
		foreach($this->merchantTrades as $t){
			$inId = JavaBlockMap::blockItemId($t[0]);
			$outId = JavaBlockMap::blockItemId($t[2]);
			$this->writeSlot($b, $inId === null ? null : [$inId, $t[1]]);
			$this->writeSlot($b, $outId === null ? null : [$outId, $t[3]]);
			$this->writeSlot($b, null); //第二付款
			$b->writeBool(($t[5] ?? 0) >= $t[4]); //disabled(售罄)
			$b->writeInt($t[5] ?? 0); //uses
			$b->writeInt($t[4]); //maxUses
			$b->writeInt(1); //xp
			$b->writeInt(0); //specialPrice
			$b->writeFloat(0.05); //priceMultiplier
			$b->writeInt(0); //demand
		}
		$b->writeVarInt(1); //villager level
		$b->writeVarInt(0); //experience
		$b->writeBool(false); //isRegularVillager(流浪商人 false)
		$b->writeBool(false); //canRestock
		$this->sendPacket(0x27, $b->getBuffer()); //trade_list
	}

	private function openWanderingMerchant($entity) : bool{
		$this->closeWindow();
		//uses 持久化在实体 namedtag,关窗重开不重置(防无限交易)
		$savedUses = [];
		try{
			$raw = $entity->namedtag["JavaWanderingUses"] ?? null;
			$decoded = $raw !== null ? json_decode((string)$raw, true) : null;
			if(is_array($decoded)){
				$savedUses = $decoded;
			}
		}catch(\Throwable $e){
		}
		$this->merchantTrades = [];
		foreach(self::wanderingTrades() as $idx => $t){
			$t[] = max(0, min($t[4], (int)($savedUses[$idx] ?? 0))); //uses
			$this->merchantTrades[] = $t;
		}
		$this->setWindowOrigin(null, $entity->getId());
		$this->merchantEntity = $entity;
		$this->merchantEntityEid = $entity->getId();
		$this->merchantSelected = 0;
		$this->tempSlots[7] = [];
		$this->windowId = 7;
		$this->carriedItem = null;
		++$this->windowStateId;
		$p = new JavaBinaryStream();
		$p->writeVarInt(7);
		$p->writeVarInt(18); //menu type: merchant
		$p->writeString(json_encode(["text" => "Wandering Trader"], JSON_UNESCAPED_UNICODE));
		$this->sendPacket(0x2d, $p->getBuffer()); //open_window
		$this->sendWindowItems();
		$this->sendWanderingTradeList();
		return true;
	}

	/** select_trade:切换条目并自动从背包填付款槽(原版行为) */
	private function handleSelectTrade(int $index){
		if($this->windowId !== 7 or $this->merchantTrades === null){
			return;
		}
		if(!isset($this->merchantTrades[$index])){
			return;
		}
		$this->merchantSelected = $index;
		//旧付款退回背包
		foreach([0, 1] as $s){
			$item = $this->tempSlots[7][$s] ?? null;
			if($item !== null){
				$this->addToInventory($item);
				$this->tempSlots[7][$s] = null;
			}
		}
		$trade = $this->merchantTrades[$index];
		$payId = JavaBlockMap::blockItemId($trade[0]);
		if($payId !== null){
			$need = $trade[1];
			foreach(array_merge(range(36, 44), range(9, 35)) as $slot){
				if($need <= 0){
					break;
				}
				$item = $this->inventory[$slot] ?? null;
				if($item !== null and $item[0] === $payId and !isset($item[2])){
					$take = min($need, $item[1]);
					$cur = $this->tempSlots[7][0] ?? null;
					$this->tempSlots[7][0] = [$payId, ($cur[1] ?? 0) + $take];
					$need -= $take;
					if($item[1] > $take){
						$item[1] -= $take;
						$this->inventory[$slot] = $item;
					}else{
						$this->inventory[$slot] = null;
					}
				}
			}
		}
		++$this->windowStateId;
		$this->sendWindowItems();
	}

	/** 流浪商人 uses 写回实体 namedtag(实体消失/死亡则不写) */
	private function saveWanderingUses(){
		if($this->merchantTrades === null or $this->merchantEntityEid === null){
			return;
		}
		$level = $this->level();
		$entity = $level !== null ? $level->getEntity($this->merchantEntityEid) : null;
		if($entity === null or $entity->closed){
			return;
		}
		if($entity instanceof \pocketmine\entity\Living and !$entity->isAlive()){
			return;
		}
		try{
			$uses = [];
			foreach($this->merchantTrades as $t){
				$uses[] = (int)($t[5] ?? 0);
			}
			$entity->namedtag->JavaWanderingUses = new \pocketmine\nbt\tag\StringTag("JavaWanderingUses", json_encode($uses));
		}catch(\Throwable $e){
		}
	}

	/** 商人结果槽点击成交:扣付款、给货、记 uses、刷新列表 */
	private function handleMerchantResultClick() : bool{
		$result = $this->wanderingResult();
		if($result === null or $this->carriedItem !== null){
			return false;
		}
		$trade = $this->merchantTrades[$this->merchantSelected];
		$pay = $this->tempSlots[7][0];
		if($pay[1] > $trade[1]){
			$pay[1] -= $trade[1];
			$this->tempSlots[7][0] = $pay;
		}else{
			$this->tempSlots[7][0] = null;
		}
		$this->merchantTrades[$this->merchantSelected][5] = ($trade[5] ?? 0) + 1;
		$this->saveWanderingUses(); //成交即写回实体 namedtag
		$this->carriedItem = $result;
		$this->addExp(3);
		$this->sendWanderingTradeList();
		return true;
	}

	/** 手持物品(Java 槽位)与名称 */
	private function heldJavaItem() : ?array{
		return $this->inventory[36 + $this->heldSlot] ?? null;
	}

	private function consumeHeld(int $count = 1){
		if($this->gamemode === 1){
			return;
		}
		$slot = 36 + $this->heldSlot;
		$item = $this->inventory[$slot] ?? null;
		if($item === null){
			return;
		}
		if($item[1] > $count){
			$item[1] -= $count;
			$this->inventory[$slot] = $item;
		}else{
			$this->inventory[$slot] = null;
		}
		$this->sendInventory();
	}

	/**
	 * 打开 PE 世界的箱子(windowId=3);双箱自动合并为 generic_9x6(54 格)
	 */
	private function openChest(int $x, int $y, int $z) : bool{
		$level = $this->level();
		if($level === null or !$this->canInteractAt($x, $y, $z)){
			return false;
		}
		$tile = $level->getTile(new \pocketmine\math\Vector3($x, $y, $z));
		if(!($tile instanceof \pocketmine\tile\Chest) or $tile->closed or self::hasPeViewer($tile)){
			return false;
		}
		$pos = "$x,$y,$z";
		if(isset(self::$containerLocks[$pos]) and self::$containerLocks[$pos] !== $this->sessionId){
			return false; //已被其他 Java 会话打开
		}
		$this->closeWindow();
		if(!$this->acquireContainerLock($pos)){
			return false;
		}
		$tiles = [$tile];
		$shulkerColor = \pocketmine\item\ShulkerBox::tileColor($tile);
		//双箱:副箱内容接到 27-53(潜影盒永不配对)
		if($shulkerColor === null and $tile->isPaired()){
			try{
				$pair = $tile->getPair();
				if($pair instanceof \pocketmine\tile\Chest and !$pair->closed){
					if(self::hasPeViewer($pair)){
						$this->releaseContainerLock($pos);
						return false;
					}
					$tiles[] = $pair;
				}
			}catch(\Throwable $e){
			}
		}
		//双箱副箱坐标一并加锁,防从另一半打开同一双箱
		if(count($tiles) > 1){
			$pairPos = ((int)$tiles[1]->x) . "," . ((int)$tiles[1]->y) . "," . ((int)$tiles[1]->z);
			if(!$this->acquireContainerLock($pairPos)){
				$this->releaseContainerLock($pos);
				return false;
			}
		}
		$slots = count($tiles) * 27;
		$this->chestGrid = array_fill(0, $slots, null);
		$this->chestPos = $pos;
		$this->chestIsShulker = $shulkerColor !== null;
		foreach($tiles as $ti => $t){
			try{
				foreach($t->getRealInventory()->getContents() as $slot => $item){
					$si = $ti * 27 + (int)$slot;
					if($si < $slots){
						$this->chestGrid[$si] = self::javaItemOf($item);
					}
				}
			}catch(\Throwable $e){
			}
		}
		$this->chestSnapshot = $this->chestGrid;
		$this->windowId = 3;
		$this->setWindowOrigin($pos, null);
		$this->carriedItem = null;
		++$this->windowStateId;
		$p = new JavaBinaryStream();
		$p->writeVarInt(3); //windowId
		$p->writeVarInt($slots === 54 ? 5 : 2); //menu type: generic_9x6 / generic_9x3
		$title = $shulkerColor !== null ? \pocketmine\item\ShulkerBox::COLORS[$shulkerColor][1] : "Chest";
		$p->writeString(json_encode(["text" => $title], JSON_UNESCAPED_UNICODE));
		$this->sendPacket(0x2d, $p->getBuffer()); //open_window
		$this->sendWindowItems();
		return true;
	}

	/**
	 * 箱子窗口关闭:chestGrid 写回 PE tile(Level::setBlock 广播给 PE)
	 */
	private function saveChest(){
		if($this->chestGrid === null or $this->chestPos === null){
			return;
		}
		$grid = $this->chestGrid;
		$snapshot = $this->chestSnapshot;
		$pos = $this->chestPos;
		//先清状态防重入(closeWindow/close 多路径调用只生效一次)
		$this->chestGrid = null;
		$this->chestSnapshot = null;
		$this->chestPos = null;
		list($x, $y, $z) = explode(",", $pos);
		$level = $this->level();
		$tiles = [];
		if($level !== null){
			$tile = $level->getTile(new \pocketmine\math\Vector3((int)$x, (int)$y, (int)$z));
			if($tile instanceof \pocketmine\tile\Chest and !$tile->closed){
				$tiles = [$tile];
				if($tile->isPaired()){
					try{
						$pair = $tile->getPair();
						if($pair instanceof \pocketmine\tile\Chest and !$pair->closed){
							$tiles[] = $pair;
						}
					}catch(\Throwable $e){
					}
				}
			}
		}
		if($tiles === []){
			//箱子已被挖掉/世界不可用:本会话改动过的格子物品退回背包,不蒸发;
			//未改格子的物品随箱子破坏走 PE 原生掉落,不重复退回
			foreach($grid as $idx => $slot){
				if($slot !== null and ($snapshot === null or !self::sameJavaSlot($slot, $snapshot[$idx] ?? null))){
					$this->addToInventory($slot);
				}
			}
		}else{
			$this->mergeContainerSave($grid, $snapshot, $tiles, 27);
			//双箱副箱在打开期间消失:超出 tile 覆盖范围的改动格子退回背包
			for($idx = count($tiles) * 27; $idx < count($grid); ++$idx){
				$slot = $grid[$idx] ?? null;
				if($slot !== null and ($snapshot === null or !self::sameJavaSlot($slot, $snapshot[$idx] ?? null))){
					$this->addToInventory($slot);
				}
			}
			foreach($tiles as $t){
				$this->releaseContainerLock(((int)$t->x) . "," . ((int)$t->y) . "," . ((int)$t->z));
			}
		}
		$this->releaseContainerLock($pos);
	}

	/**
	 * Java slot [itemId, count, tag?] → PE Item 对象(写回 PE 容器用);附魔/名字写 PE NBT
	 */
	public static function javaToPeItem(array $slot) : \pocketmine\item\Item{
		$name = JavaBlockMap::itemIdToName($slot[0]);
		$count = max(1, (int)$slot[1]);
		$peItem = null;
		if($name !== null){
			//容器写回优先物品形态反查(wheat/cake/bed/door 等不能偷换成方块形态)
			$pe = JavaBlockMap::javaNameToPeItem($name);
			if($pe !== null){
				$peItem = \pocketmine\item\Item::get($pe[0], $pe[1], $count);
			}else{
				$stateId = JavaBlockMap::defaultState($name);
				if($stateId !== null){
					$cells = JavaBlockMap::peFromState($stateId, 0.0);
					if($cells !== []){
						$pe = $cells[0];
						$peItem = \pocketmine\item\Item::get($pe[3], $pe[4], $count);
					}
					//未知/拒绝的方块:丢弃,不再兜底变石头
				}
			}
		}
		if($peItem === null){
			return \pocketmine\item\Item::get(0, 0, 0); //air(丢弃)
		}
		//潜影盒内容写回:tag.shulker → BlockEntityTag.Items
		if($peItem->getId() === \pocketmine\item\Item::SHULKER_BOX and !empty($slot[2]["shulker"])){
			$entries = [];
			foreach($slot[2]["shulker"] as $pair){
				$sub = self::javaToPeItem($pair[1]);
				if($sub->getId() !== 0){
					$entries[] = \pocketmine\item\ShulkerBox::entryFromItem((int)$pair[0], $sub);
				}
			}
			if($entries !== []){
				$list = new \pocketmine\nbt\tag\ListTag("Items", $entries);
				$list->setTagType(\pocketmine\nbt\NBT::TAG_Compound);
				$peItem->setCustomBlockData(new \pocketmine\nbt\tag\CompoundTag("BlockEntityTag", ["Items" => $list]));
			}
		}
		//药水类型写回 meta(tag.potion,见 javaItemOf)
		if(($peItem->getId() === \pocketmine\item\Item::POTION or $peItem->getId() === \pocketmine\item\Item::SPLASH_POTION)
			and isset($slot[2]["potion"])){
			$peItem->setDamage(max(0, (int)$slot[2]["potion"]));
		}
		//烟花飞行时长写回 meta
		if($peItem->getId() === \pocketmine\item\Item::FIREWORK_ROCKET){
			$peItem->setDamage(max(1, min(3, (int)($slot[2]["flight"] ?? 1))));
		}
		if($name === "totem_of_undying"){
			//写回 PE 容器:补 NBT 标记+改名(meta 2 载体已由 javaNameToPeItem 给出)
			$peItem = \pocketmine\item\TotemOfUndying::create($count);
		}
		//耐久损耗写回(工具/盔甲 meta);与 PE 侧修补共用同一数值
		if(!empty($slot[2]["damage"]) and ($peItem->isTool() or $peItem->isArmor())){
			$peItem->setDamage(max(0, (int)$slot[2]["damage"]));
		}
		//Java tag → PE NBT(ench/display)
		$tag = $slot[2] ?? null;
		if($tag !== null and (!empty($tag["ench"]) or !empty($tag["name"]))){
			try{
				//图腾已有标记 NBT,在其基础上合并,别把身份冲掉
				$existing = $peItem->getNamedTag();
				$nbt = $existing !== null ? $existing : new \pocketmine\nbt\tag\CompoundTag("", []);
				if(!empty($tag["ench"])){
					$enchList = [];
					foreach($tag["ench"] as $e){
						$peEnchId = JavaBlockMap::javaEnchToPe((string)$e[0]);
						if($peEnchId !== null){
							$enchList[] = new \pocketmine\nbt\tag\CompoundTag("", [
								new \pocketmine\nbt\tag\ShortTag("id", $peEnchId),
								new \pocketmine\nbt\tag\ShortTag("lvl", max(1, min(32767, (int)$e[1]))),
							]);
						}
					}
					if($enchList !== []){
						$lt = new \pocketmine\nbt\tag\ListTag("ench", $enchList);
						$lt->setTagType(\pocketmine\nbt\NBT::TAG_Compound);
						$nbt->ench = $lt;
					}
				}
		if($tag === null or (empty($tag["ench"]) and empty($tag["name"]) and empty($tag["damage"])
			and empty($tag["shulker"]) and empty($tag["flight"]) and empty($tag["charged"]))){
		}
		if(!empty($tag["name"])){
					$nbt->display = new \pocketmine\nbt\tag\CompoundTag("display", [
						new \pocketmine\nbt\tag\StringTag("Name", (string)$tag["name"]), //0.14 纯文本
					]);
				}
				if(count($nbt) > 0){
					$peItem->setNamedTag($nbt);
				}
			}catch(\Throwable $e){
			}
		}
		return $peItem;
	}

	/**
	 * Java 侧经验修补:候选 = 盔甲槽 5-8 + 主手 + 副手 45,
	 * 只修 tag.ench 含 minecraft:mending 且 tag.damage > 0 的。
	 * 返回消耗的经验点数;修过则全量同步物品栏(damage 走 NBT Damage 字段)。
	 */
	private function repairWithMendingJava(int $exp) : int{
		$used = 0;
		$changed = false;
		while($exp > 0){
			$candidates = [];
			foreach([5, 6, 7, 8, 36 + $this->heldSlot, 45] as $slot){
				$item = $this->inventory[$slot] ?? null;
				if($item === null or empty($item[2]["ench"]) or empty($item[2]["damage"])){
					continue;
				}
				foreach($item[2]["ench"] as $e){
					if($e[0] === "minecraft:mending"){
						$candidates[] = $slot;
						break;
					}
				}
			}
			if($candidates === []){
				break;
			}
			$slot = $candidates[mt_rand(0, count($candidates) - 1)];
			$item = $this->inventory[$slot];
			$repair = min((int)$item[2]["damage"], $exp * 2);
			$cost = (int)ceil($repair / 2);
			$item[2]["damage"] = (int)$item[2]["damage"] - $repair;
			if($item[2]["damage"] <= 0){
				unset($item[2]["damage"]);
			}
			$this->inventory[$slot] = $item;
			$exp -= $cost;
			$used += $cost;
			$changed = true;
		}
		if($changed){
			$this->sendInventory();
		}
		return $used;
	}

	/**
	 * 挖矿经验 + experience 包(0x54);支持负数(附魔消耗),不小于 0
	 */
	private function addExp(int $n){
		//经验修补:正经验先修装备耐久(每点修 2 点),剩余才进经验条
		if($n > 0){
			$n -= $this->repairWithMendingJava($n);
		}
		$this->exp = max(0, $this->exp + $n);
		$level = (int)($this->exp / 20);
		$bar = ($this->exp % 20) / 20;
		$body = new JavaBinaryStream();
		$body->writeFloat($bar);
		$body->writeVarInt($level);
		$body->writeVarInt($this->exp);
		$this->sendPacket(0x54, $body->getBuffer()); //experience
	}

	/**
	 * PE 实体的药水效果 → Java(entity_effect 0x69)
	 */
	public function sendPeEffect(int $eid, int $effectId, int $amplifier, int $duration){
		$body = new JavaBinaryStream();
		$body->writeVarInt($eid);
		$body->writeByte($effectId);
		$body->writeByte($amplifier);
		$body->writeVarInt($duration);
		$body->writeByte(0); //flags: 无环境/无粒子隐藏
		$this->sendPacket(0x69, $body->getBuffer()); //entity_effect
	}

	/**
	 * PE 实体的效果移除 → Java(remove_entity_effect 0x3c)
	 */
	public function sendPeEffectRemove(int $eid, int $effectId){
		$body = new JavaBinaryStream();
		$body->writeVarInt($eid);
		$body->writeByte($effectId);
		$this->sendPacket(0x3c, $body->getBuffer()); //remove_entity_effect
	}

	/**
	 * 天气同步(game_state_change 0x1d:reason 1=开始下雨 2=停止)
	 */
	public function sendWeather(bool $raining){
		$body = new JavaBinaryStream();
		$body->writeByte($raining ? 1 : 2);
		$body->writeFloat(0);
		$this->sendPacket(0x1d, $body->getBuffer()); //game_state_change
	}

	/**
	 * 临时槽(酿造台/附魔台/铁砧)关闭时退回背包
	 */
	private function returnTempSlots(int $windowId){
		if(isset($this->tempSlots[$windowId])){
			foreach($this->tempSlots[$windowId] as $item){
				if($item !== null){
					$this->addToInventory($item);
				}
			}
			unset($this->tempSlots[$windowId]);
		}
	}

	/**
	 * 打开 PE 酿造台(windowId=4,menu type 10):0-2 药水瓶 3 燃料 4 材料,从 tile 读入
	 */
	private function openBrewingStand(int $x, int $y, int $z) : bool{
		$level = $this->level();
		if($level === null or !$this->canInteractAt($x, $y, $z)){
			return false;
		}
		$tile = $level->getTile(new \pocketmine\math\Vector3($x, $y, $z));
		if(!($tile instanceof \pocketmine\tile\BrewingStand) or $tile->closed or self::hasPeViewer($tile)){
			return false;
		}
		$pos = "$x,$y,$z";
		if(isset(self::$containerLocks[$pos]) and self::$containerLocks[$pos] !== $this->sessionId){
			return false;
		}
		$this->closeWindow();
		if(!$this->acquireContainerLock($pos)){
			return false;
		}
		//显式槽位翻译:Java 0-2=药水瓶 3=燃料 4=原料;PE 0=原料 1-3=药水瓶(无燃料槽)
		//旧代码同序直拷,原料落进瓶子槽、Java 原料写回 PE 槽 4 越界蒸发
		$this->tempSlots[4] = array_fill(0, 5, null);
		$this->brewPos = $pos;
		try{
			$inv = $tile->getRealInventory();
			$this->tempSlots[4][4] = self::javaItemOf($inv->getItem(0)); //PE 原料 -> Java 4
			for($i = 0; $i < 3; ++$i){
				$this->tempSlots[4][$i] = self::javaItemOf($inv->getItem($i + 1)); //PE 瓶 1-3 -> Java 0-2
			}
			//燃料槽/燃料余量/酿造进度存 tile namedtag(PE 无对应槽位)
			$rawFuel = $tile->namedtag["JavaBrewFuel"] ?? null;
			$fuel = $rawFuel !== null ? json_decode((string)$rawFuel, true) : null;
			$this->tempSlots[4][3] = is_array($fuel) ? self::sanitizeSavedSlot($fuel) : null;
			$this->brewFuelCharges = isset($tile->namedtag->JavaBrewFuelCharges)
				? max(0, min(20, (int)$tile->namedtag["JavaBrewFuelCharges"])) : 0;
			$cookTime = isset($tile->namedtag->CookTime) ? (int)$tile->namedtag["CookTime"] : 0;
			$this->brewTimeLeft = ($cookTime > 0 and $cookTime < \pocketmine\tile\BrewingStand::MAX_BREW_TIME) ? $cookTime : 0;
		}catch(\Throwable $e){
		}
		$this->brewSig = null;
		$this->brewSnapshot = $this->tempSlots[4];
		$this->windowId = 4;
		$this->setWindowOrigin($pos, null);
		$this->carriedItem = null;
		++$this->windowStateId;
		$p = new JavaBinaryStream();
		$p->writeVarInt(4);
		$p->writeVarInt(10); //menu type: brewing_stand
		$p->writeString(json_encode(["text" => "Brewing Stand"], JSON_UNESCAPED_UNICODE));
		$this->sendPacket(0x2d, $p->getBuffer());
		$this->sendWindowItems();
		$this->sendBrewProperties();
		return true;
	}

	/** Java 酿造格 -> PE 槽位序 [原料, 瓶0, 瓶1, 瓶2](燃料单独持久化) */
	private static function brewGridToPe(array $grid) : array{
		return [$grid[4] ?? null, $grid[0] ?? null, $grid[1] ?? null, $grid[2] ?? null];
	}

	/** 酿造台窗口属性:0=剩余酿造 tick,1=燃料余量 */
	private function sendBrewProperties(){
		if($this->windowId !== 4){
			return;
		}
		foreach([0 => $this->brewTimeLeft, 1 => $this->brewFuelCharges] as $prop => $value){
			$p = new JavaBinaryStream();
			$p->writeUByte(4);
			$p->writeShort($prop);
			$p->writeShort(max(0, min(32767, $value)));
			$this->sendPacket(0x12, $p->getBuffer()); //craft_progress_bar
		}
	}

	/**
	 * Java 酿造 tick:窗口打开期间 PE tile 酿造被容器锁暂停,这里按原版
	 * 400 tick/次、烈焰粉燃料 20 次推进;原料/瓶子变化重置计时。
	 * 完成时只酿每瓶 1 个(叠放余量退回背包),原料扣 1。
	 */
	private function tickBrewing(){
		if($this->windowId !== 4 or !isset($this->tempSlots[4])){
			return;
		}
		$grid = $this->tempSlots[4];
		$ingredient = $grid[4] ?? null;
		$sig = json_encode([$ingredient, $grid[0] ?? null, $grid[1] ?? null, $grid[2] ?? null]);
		if($this->brewSig !== null and $sig !== $this->brewSig){
			$this->brewTimeLeft = 0; //原料/瓶子被换:重新计时
		}
		$this->brewSig = $sig;
		if($ingredient === null){
			$this->brewTimeLeft = 0;
			return;
		}
		$peIngredient = self::javaToPeItem($ingredient);
		$recipes = [];
		$cm = Server::getInstance()->getCraftingManager();
		for($i = 0; $i < 3; ++$i){
			$bottle = $grid[$i] ?? null;
			if($bottle === null){
				continue;
			}
			$recipe = $cm->matchBrewingRecipe($peIngredient, self::javaToPeItem($bottle));
			if($recipe !== null){
				$recipes[$i] = $recipe;
			}
		}
		if($recipes === []){
			$this->brewTimeLeft = 0;
			return;
		}
		if($this->brewTimeLeft <= 0){
			//开酿需燃料:无余量时消耗 1 烈焰粉换 20 次
			if($this->brewFuelCharges <= 0){
				$fuel = $grid[3] ?? null;
				$fuelName = $fuel === null ? null : JavaBlockMap::itemIdToName((int)$fuel[0]);
				if($fuelName !== "blaze_powder" or (int)$fuel[1] <= 0){
					return; //无燃料不酿(原版)
				}
				--$fuel[1];
				$this->tempSlots[4][3] = $fuel[1] > 0 ? $fuel : null;
				$this->brewFuelCharges = 20;
				++$this->windowStateId;
				$this->sendWindowItems();
			}
			$this->brewTimeLeft = \pocketmine\tile\BrewingStand::MAX_BREW_TIME;
		}
		--$this->brewTimeLeft;
		if($this->tickCount % 5 === 0 or $this->brewTimeLeft <= 0){
			$this->sendBrewProperties();
		}
		if($this->brewTimeLeft > 0){
			return;
		}
		//酿造完成
		$this->brewFuelCharges = max(0, $this->brewFuelCharges - 1);
		foreach($recipes as $i => $recipe){
			$bottle = $this->tempSlots[4][$i];
			if($bottle !== null and (int)$bottle[1] > 1){
				$rest = $bottle;
				$rest[1] = (int)$bottle[1] - 1;
				$this->addToInventory($rest); //叠放余量退回,不整组变 1
			}
			$this->tempSlots[4][$i] = self::javaItemOf(clone $recipe->getResult());
		}
		$ing = $this->tempSlots[4][4];
		if($ing !== null){
			--$ing[1];
			$this->tempSlots[4][4] = $ing[1] > 0 ? $ing : null;
		}
		$this->brewSig = null;
		++$this->windowStateId;
		$this->sendWindowItems();
		$this->sendBrewProperties();
	}

	/**
	 * 酿造台关闭:按翻译后槽位合并写回 PE tile,燃料/进度存 namedtag,
	 * 写回失败格子由 mergeContainerSave 退回背包;清空临时槽防重复退回
	 */
	private function saveBrewingStand(){
		if(!isset($this->tempSlots[4]) or $this->brewPos === null){
			return;
		}
		$grid = $this->tempSlots[4];
		$snapshot = $this->brewSnapshot;
		$pos = $this->brewPos;
		unset($this->tempSlots[4]);
		$this->brewSnapshot = null;
		$this->brewPos = null;
		list($x, $y, $z) = explode(",", $pos);
		$level = $this->level();
		$tile = $level !== null ? $level->getTile(new \pocketmine\math\Vector3((int)$x, (int)$y, (int)$z)) : null;
		if($tile instanceof \pocketmine\tile\BrewingStand and !$tile->closed){
			$this->mergeContainerSave(
				self::brewGridToPe($grid),
				$snapshot !== null ? self::brewGridToPe($snapshot) : null,
				[$tile], 4
			);
			try{
				$fuel = $grid[3] ?? null;
				if($fuel !== null){
					$tile->namedtag->JavaBrewFuel = new \pocketmine\nbt\tag\StringTag("JavaBrewFuel", json_encode($fuel));
				}else{
					unset($tile->namedtag->JavaBrewFuel);
				}
				$tile->namedtag->JavaBrewFuelCharges = new \pocketmine\nbt\tag\IntTag("JavaBrewFuelCharges", $this->brewFuelCharges);
				$tile->namedtag->CookTime = new \pocketmine\nbt\tag\ShortTag("CookTime",
					$this->brewTimeLeft > 0 ? $this->brewTimeLeft : \pocketmine\tile\BrewingStand::MAX_BREW_TIME);
			}catch(\Throwable $e){
				if(($grid[3] ?? null) !== null){
					$this->addToInventory($grid[3]); //燃料持久化失败退回,不蒸发
				}
			}
		}else{
			//酿造台已被挖掉:改动过的格子(含燃料)退回背包,未改的随破坏走 PE 掉落
			foreach($grid as $idx => $slot){
				if($slot !== null and ($snapshot === null or !self::sameJavaSlot($slot, $snapshot[$idx] ?? null))){
					$this->addToInventory($slot);
				}
			}
		}
		$this->brewTimeLeft = 0;
		$this->brewSig = null;
		$this->releaseContainerLock($pos);
	}

	/**
	 * 打开附魔台(windowId=5,menu type 12;PE 附魔台无存储,纯临时槽 + 退回)
	 * 坐标用于数书架:原版规则为台子周围 2 格环、同高与高一层、中间须为空气,上限 15
	 */
	private function openEnchanting(int $x, int $y, int $z){
		$this->closeWindow();
		$this->tempSlots[5] = [];
		$this->windowId = 5;
		$this->setWindowOrigin("$x,$y,$z", null);
		$this->enchantPos = "$x,$y,$z";
		$this->enchantSeed = mt_rand();
		$this->enchantCosts = [0, 0, 0];
		$this->enchantOffers = [null, null, null];
		$this->enchantOfferSig = null;
		$this->carriedItem = null;
		++$this->windowStateId;
		$p = new JavaBinaryStream();
		$p->writeVarInt(5);
		$p->writeVarInt(12); //menu type: enchanting
		$p->writeString(json_encode(["text" => "Enchant"], JSON_UNESCAPED_UNICODE));
		$this->sendPacket(0x2d, $p->getBuffer());
		$this->sendWindowItems();
	}

	/** 数附魔台周围有效书架(原版:2 格环 + 中间空气,同高/高一层,上限 15) */
	private function countBookshelves() : int{
		if($this->enchantPos === null){
			return 0;
		}
		$level = $this->level();
		if($level === null){
			return 0;
		}
		list($x, $y, $z) = array_map("intval", explode(",", $this->enchantPos));
		$count = 0;
		for($dy = 0; $dy <= 1; ++$dy){
			for($dz = -2; $dz <= 2; ++$dz){
				for($dx = -2; $dx <= 2; ++$dx){
					if(abs($dx) !== 2 and abs($dz) !== 2){
						continue;
					}
					if($level->getBlockIdAt($x + $dx, $y + $dy, $z + $dz) !== 47){ //bookshelf
						continue;
					}
					//书架与台子之间一格须为空气(原版 power 判定)
					$mx = $x + intdiv($dx, 2);
					$mz = $z + intdiv($dz, 2);
					if($level->getBlockIdAt($mx, $y + $dy, $mz) === 0){
						++$count;
					}
				}
			}
		}
		return min(15, $count);
	}

	/**
	 * 槽 0 物品变化时按核心 Enchantment 系统重掷三档 offers
	 * 成本公式与 PE EnchantInventory 一致(原版):base=rand(1,8)+书架/2+rand(0,书架)
	 */
	private function refreshEnchantOffers(){
		$slot = $this->tempSlots[5][0] ?? null;
		$sig = $slot === null ? "" : json_encode($slot);
		if($sig === $this->enchantOfferSig){
			return;
		}
		$this->enchantOfferSig = $sig;
		$this->enchantCosts = [0, 0, 0];
		$this->enchantOffers = [null, null, null];
		if($slot === null or !empty($slot[2]["ench"])){
			return; //空槽/已附魔:不可再附(原版规则)
		}
		$peItem = self::javaToPeItem($slot);
		if($peItem->getId() === 0){
			return;
		}
		$ability = \pocketmine\item\enchantment\Enchantment::getEnchantAbility($peItem);
		if($ability <= 0){
			return; //不可附魔物品
		}
		$shelves = $this->countBookshelves();
		$base = mt_rand(1, 8) + intdiv($shelves, 2) + mt_rand(0, $shelves);
		$costs = [max(intdiv($base, 3), 1), intdiv($base * 2, 3) + 1, max($base, $shelves * 2)];
		for($i = 0; $i < 3; ++$i){
			$offer = $this->rollCoreEnchantments($peItem, $costs[$i], $ability);
			if($offer !== []){
				$this->enchantCosts[$i] = $costs[$i];
				$this->enchantOffers[$i] = $offer;
			}
		}
	}

	/**
	 * 核心附魔抽取:修正等级 → EnchantmentLevelTable 候选 → 按权重抽 1 条,
	 * 再按原版概率追加额外附魔(去冲突)。返回 [[peEnchId, lvl], ...]
	 */
	private function rollCoreEnchantments(\pocketmine\item\Item $peItem, int $cost, int $ability) : array{
		$k = $cost + mt_rand(0, (int)round(round($ability / 4) * 2)) + 1;
		$bonus = ((mt_rand() / mt_getrandmax()) + (mt_rand() / mt_getrandmax()) - 1) * 0.15 + 1;
		$modified = (int)round($k * $bonus + 0.5);
		$possible = \pocketmine\item\enchantment\EnchantmentLevelTable::getPossibleEnchantments($peItem, max(1, $modified));
		$result = [];
		while($possible !== []){
			$picked = self::weightedEnchantPick($possible);
			if($picked === null){
				break;
			}
			$result[] = [$picked->getId(), $picked->getLevel()];
			$possible = self::removeEnchantConflicts($picked, $possible);
			$modified = intdiv($modified, 2);
			if(mt_rand(0, 50) > $modified + 1){
				break; //原版追加概率:rand(0,50) <= modified/2+1 才继续
			}
		}
		return $result;
	}

	/** @param \pocketmine\item\enchantment\Enchantment[] $possible */
	private static function weightedEnchantPick(array $possible){
		$total = 0;
		$weights = [];
		foreach($possible as $idx => $ench){
			$w = \pocketmine\item\enchantment\Enchantment::getEnchantWeight($ench->getId());
			$weights[$idx] = max(1, $w);
			$total += $weights[$idx];
		}
		if($total <= 0){
			return null;
		}
		$v = mt_rand(1, $total);
		foreach($weights as $idx => $w){
			$v -= $w;
			if($v <= 0){
				return $possible[$idx];
			}
		}
		return end($possible);
	}

	/** 两附魔是否冲突(同 id/保护系/锋利系/精准vs时运/无限vs经验修补) */
	private static function enchantsConflict(int $a, int $b) : bool{
		if($a === $b){
			return true;
		}
		if($a <= 4 and $b <= 4){
			return true;
		}
		if($a >= 9 and $a <= 11 and $b >= 9 and $b <= 11){
			return true;
		}
		if(($a === 16 and $b === 18) or ($a === 18 and $b === 16)){
			return true;
		}
		if(($a === 22 and $b === 26) or ($a === 26 and $b === 22)){
			return true; //无限 vs 经验修补
		}
		return false;
	}

	/** 附魔是否适用于该 PE 物品(书接受全部;修补适用于可附魔装备) */
	private static function enchantApplicable(\pocketmine\item\Item $peItem, int $peEnchId) : bool{
		if($peItem->getId() === \pocketmine\item\Item::BOOK){
			return true;
		}
		if($peEnchId === \pocketmine\item\enchantment\Enchantment::TYPE_MENDING){
			return \pocketmine\item\enchantment\Enchantment::getEnchantAbility($peItem) > 0;
		}
		for($lvl = 1; $lvl <= 100; ++$lvl){
			foreach(\pocketmine\item\enchantment\EnchantmentLevelTable::getPossibleEnchantments($peItem, $lvl) as $ench){
				if($ench->getId() === $peEnchId){
					return true;
				}
			}
		}
		return false;
	}

	/** 去掉与已抽附魔冲突的候选(同 id/保护系互斥/锋利系互斥/精准vs时运/无限vs经验修补类) */
	private static function removeEnchantConflicts($picked, array $possible) : array{
		$pid = $picked->getId();
		$out = [];
		foreach($possible as $ench){
			if(self::enchantsConflict($ench->getId(), $pid)){
				continue;
			}
			$out[] = $ench;
		}
		return $out;
	}

	/** 附魔台窗口属性(craft_progress_bar 0x12):0-2 成本,3 种子,4-6 提示附魔,7-9 提示等级 */
	private function sendEnchantProperties(){
		for($i = 0; $i < 3; ++$i){
			$p = new JavaBinaryStream();
			$p->writeUByte(5);
			$p->writeShort($i);
			$p->writeShort($this->enchantCosts[$i]);
			$this->sendPacket(0x12, $p->getBuffer());
		}
		$p = new JavaBinaryStream();
		$p->writeUByte(5);
		$p->writeShort(3);
		$p->writeShort($this->enchantSeed & 0xffff);
		$this->sendPacket(0x12, $p->getBuffer());
		//提示附魔注册表数字 id 未核实,发 -1 表示不提示,避免显示错误附魔名;实际结果以 offers 为准
		for($i = 4; $i <= 9; ++$i){
			$p = new JavaBinaryStream();
			$p->writeUByte(5);
			$p->writeShort($i);
			$p->writeShort(-1);
			$this->sendPacket(0x12, $p->getBuffer());
		}
	}

	/**
	 * 执行附魔点击:校验 offers/等级/青金石,扣 (option+1) 级与青金石,
	 * 附魔写回槽 0 tag(ench),经 javaToPeItem 落 PE NBT,双端一致。书 → 附魔书。
	 */
	private function handleEnchantClick(int $option){
		if($this->windowId !== 5 or !$this->requireWindowValid()){
			return;
		}
		if($option < 0 or $option > 2 or ($this->enchantOffers[$option] ?? null) === null){
			return;
		}
		$item = $this->tempSlots[5][0] ?? null;
		if($item === null or !empty($item[2]["ench"])){
			return;
		}
		//offers 必须对应当前槽 0 物品:换过物品先重掷,不拿旧 offers 附新物品
		if(json_encode($item) !== $this->enchantOfferSig){
			$this->refreshEnchantOffers();
			++$this->windowStateId;
			$this->sendWindowItems();
			return;
		}
		//适用/冲突校验(扣费前):不适用或互相冲突的 offer 整档拒绝
		$peItem = self::javaToPeItem($item);
		$offerIds = [];
		foreach($this->enchantOffers[$option] as $e){
			if(!self::enchantApplicable($peItem, (int)$e[0])){
				return;
			}
			foreach($offerIds as $prev){
				if(self::enchantsConflict((int)$e[0], $prev)){
					return;
				}
			}
			$offerIds[] = (int)$e[0];
		}
		$cost = $this->enchantCosts[$option];
		$lapisNeed = $option + 1;
		$lapis = $this->tempSlots[5][1] ?? null;
		$lapisName = $lapis === null ? null : JavaBlockMap::itemIdToName($lapis[0]);
		if($this->gamemode !== 1){
			if($lapisName !== "lapis_lazuli" or $lapis[1] < $lapisNeed){
				return;
			}
			if(intdiv($this->exp, 20) < $cost){
				return; //等级不足(本服经验模型:20 点 = 1 级)
			}
			$lapis[1] -= $lapisNeed;
			$this->tempSlots[5][1] = $lapis[1] > 0 ? $lapis : null;
			$this->addExp(-$lapisNeed * 20); //扣 option+1 级,保留级内进度
		}
		$tag = $item[2] ?? [];
		$enchs = [];
		foreach($this->enchantOffers[$option] as $e){
			$javaId = JavaBlockMap::ENCH_PE_TO_JAVA[$e[0]] ?? null;
			if($javaId !== null){
				$enchs[] = [$javaId, $e[1]];
			}
		}
		if($enchs === []){
			return;
		}
		$tag["ench"] = $enchs;
		$itemId = $item[0];
		if(JavaBlockMap::itemIdToName($itemId) === "book"){
			$bookId = JavaBlockMap::blockItemId("enchanted_book");
			if($bookId !== null){
				$itemId = $bookId;
			}
		}
		//只附魔 1 件:整组余量退回背包(书同理,只耗 1 本变附魔书)
		if((int)$item[1] > 1){
			$rest = $item;
			$rest[1] = (int)$item[1] - 1;
			$this->addToInventory($rest);
		}
		$this->tempSlots[5][0] = [$itemId, 1, $tag];
		$this->enchantSeed = mt_rand();
		$this->enchantOfferSig = null; //强制重掷(已附魔 → costs 归零)
		++$this->windowStateId;
		$this->sendWindowItems();
		$this->broadcastEquipment();
	}

	/**
	 * 打开铁砧(windowId=6,menu type 7;改名/附魔功能未接,槽位临时存取)
	 */
	private function openAnvil(int $x = 0, int $y = 0, int $z = 0){
		$this->closeWindow();
		$this->tempSlots[6] = [];
		$this->anvilName = null;
		$this->windowId = 6;
		$this->setWindowOrigin("$x,$y,$z", null);
		$this->carriedItem = null;
		++$this->windowStateId;
		$p = new JavaBinaryStream();
		$p->writeVarInt(6);
		$p->writeVarInt(7); //menu type: anvil
		$p->writeString(json_encode(["text" => "Anvil"], JSON_UNESCAPED_UNICODE));
		$this->sendPacket(0x2d, $p->getBuffer());
		$this->sendWindowItems();
	}

	/**
	 * PE 实体死亡(Entity::kill 挂钩):Java 端倒地动画(health=0)后销毁
	 */
	public function onPeEntityDeath(int $eid){
		$this->peDeathTimes[$eid] = microtime(true);
	}

	/**
	 * PE 实体血量同步(entity_metadata index 9 float)
	 */
	private function sendEntityHealth(int $eid, float $health){
		$m = new JavaBinaryStream();
		$m->writeVarInt($eid);
		$m->writeVarInt(9); //index 9 = health
		$m->writeVarInt(2); //type float
		$m->writeFloat($health);
		$m->writeByte(0xff);
		$this->sendPacket(0x50, $m->getBuffer()); //entity_metadata
	}

	/**
	 * 骑乘:Java 玩家坐上 PE 船(set_passengers 0x57 + PE 侧 SetEntityLink + 每 tick 位置跟随)
	 */
	public function mountPeEntity(int $peEid){
		$this->ridingEid = $peEid;
		$b = new JavaBinaryStream();
		$b->writeVarInt($peEid);
		$b->writeVarInt(1);
		$b->writeVarInt($this->getEntityId());
		$this->sendPacket(0x57, $b->getBuffer()); //set_passengers
		//PE 玩家眼里 Java 玩家也坐上去
		try{
			$pk = new \pocketmine\network\protocol\SetEntityLinkPacket();
			$pk->from = $this->getPeEntityId();
			$pk->to = $peEid;
			$pk->type = \pocketmine\network\protocol\SetEntityLinkPacket::TYPE_RIDE;
			Server::broadcastPacket($this->peObservers(), $pk);
		}catch(\Throwable $e){
		}
	}

	public function dismountPeEntity(){
		$this->vehicleInput = [0.0, 0.0];
		$this->vehicleJump = false;
		$this->rideJumpVel = 0.0;
		if($this->ridingEid === null){
			return;
		}
		$eid = $this->ridingEid;
		$this->ridingEid = null;
		//乘客清空
		$b = new JavaBinaryStream();
		$b->writeVarInt($eid);
		$b->writeVarInt(0);
		$this->sendPacket(0x57, $b->getBuffer()); //set_passengers
		try{
			$pk = new \pocketmine\network\protocol\SetEntityLinkPacket();
			$pk->from = $this->getPeEntityId();
			$pk->to = $eid;
			$pk->type = \pocketmine\network\protocol\SetEntityLinkPacket::TYPE_REMOVE;
			Server::broadcastPacket($this->peObservers(), $pk);
		}catch(\Throwable $e){
		}
	}

	/**
	 * 乘坐跟随:每 2 tick 把 Java 玩家钉在船上
	 */
	private function tickRiding(){
		if($this->ridingEid === null){
			return;
		}
		$boat = null;
		foreach($this->peEntities as $info){
			if($info[6] === $this->ridingEid){
				$boat = $info[0];
				break;
			}
		}
		if($boat === null or $boat->closed){
			$this->dismountPeEntity();
			return;
		}
		if(++$this->rideTick % 2 !== 0){
			return;
		}
		//无 vehicle_move 上报时按 steer 输入服务端推进马类载具
		if(!($boat instanceof \pocketmine\entity\Boat) and ($this->vehicleInput[1] !== 0.0 or $this->vehicleInput[0] !== 0.0)){
			$yawRad = deg2rad($this->yaw);
			$speed = $this->vehicleInput[1] * 0.45;
			$strafe = $this->vehicleInput[0] * 0.15;
			$nx = $boat->x - sin($yawRad) * $speed + cos($yawRad) * $strafe;
			$nz = $boat->z + cos($yawRad) * $speed + sin($yawRad) * $strafe;
			$ny = $boat->y;
			if($this->rideJumpVel > 0.0 or $this->vehicleJump){
				$ny += max($this->rideJumpVel, $this->vehicleJump ? 0.3 : 0.0);
				$this->rideJumpVel = max(0.0, $this->rideJumpVel - 0.08);
			}
			try{
				$boat->setPositionAndRotation(new \pocketmine\math\Vector3($nx, $ny, $nz), $this->yaw, 0);
			}catch(\Throwable $e){
			}
		}
		$seat = $boat instanceof \pocketmine\entity\Boat ? 0.4 : 1.4;
		$this->position = [$boat->x, $boat->y + $seat, $boat->z];
		$body = new JavaBinaryStream();
		$body->writeVarInt($this->getEntityId());
		$body->writeDouble($boat->x);
		$body->writeDouble($boat->y + $seat);
		$body->writeDouble($boat->z);
		$body->writeUByte((int)round($boat->yaw * 256 / 360) & 0xff);
		$body->writeUByte(0);
		$body->writeBool(false);
		$body->writeVarInt(mt_rand(2, 1000000));
		$body->writeBool(false);
		$this->sendPacket(0x66, $body->getBuffer()); //entity_teleport(带 confirm 的玩家传送)
	}

	/**
	 * 睡觉:夜晚右键床 → 时间跳到黎明(两端时间自动同步);白天提示
	 */
	private function interactSleep(int $x = 0, int $y = 0, int $z = 0){
		$level = $this->level();
		if($level === null){
			return;
		}
		//下界/末地床爆炸(原版),不设出生点
		if($level->getDimension() !== \pocketmine\level\Level::DIMENSION_NORMAL){
			$ex = new \pocketmine\level\Explosion(
				new \pocketmine\level\Position($x + 0.5, $y + 0.5, $z + 0.5, $level), 5.0, null);
			$ex->explode();
			return;
		}
		//床设出生点(带 level,持久化):白天也设,与 PE Bed 一致
		$this->setSpawnPoint(new \pocketmine\level\Position($x + 0.5, $y + 1.0, $z + 0.5, $level));
		$this->sendSystemChat("Respawn point set");
		$time = $level->getTime() % \pocketmine\level\Level::TIME_FULL;
		if($time < \pocketmine\level\Level::TIME_NIGHT or $time >= \pocketmine\level\Level::TIME_SUNRISE){
			$this->sendSystemChat("You can only sleep at night");
			return;
		}
		$level->setTime(\pocketmine\level\Level::TIME_SUNRISE);
		$this->sendSystemChat("You slept through the night");
	}

	/**
	 * Java 玩家右键 PE 实体(use_entity interact):
	 * 命名牌/拴绳/喂食/剪毛/挤奶优先,其次商人交易、驴骡箱(潜行)、骑乘(船/马类)。
	 * 马/驴/骡/流浪商人实体由内容包提供(基线无此类),按类名与通用接口识别,合并后自动接上。
	 */
	private function interactPeEntity(int $targetEid){
		$level = $this->level();
		if($level === null){
			return;
		}
		$entity = $level->getEntity($targetEid);
		if($entity === null or $entity->closed){
			return;
		}
		$dist = sqrt(($entity->x - $this->position[0]) ** 2 + ($entity->y - $this->position[1]) ** 2 + ($entity->z - $this->position[2]) ** 2);
		if($dist > 8.0){
			return;
		}
		$class = get_class($entity);
		$held = $this->heldJavaItem();
		$heldName = $held === null ? "" : (JavaBlockMap::itemIdToName($held[0]) ?? "");

		//命名牌:手持已改名的 name_tag 右键生物
		if($heldName === "name_tag" and !empty($held[2]["name"])){
			try{
				$entity->setNameTag($held[2]["name"]);
				$entity->setNameTagVisible(true);
			}catch(\Throwable $e){
			}
			$this->consumeHeld(1);
			$this->sendSystemChat("§a已命名:" . $held[2]["name"]);
			return;
		}
		//拴绳:右键拴上/再右键解开(状态静态表,tickLeash 拉拽跟随)
		if($heldName === "lead"){
			if((self::$leashedBy[$targetEid] ?? null) === $this->sessionId){
				unset(self::$leashedBy[$targetEid]);
				$leadId = JavaBlockMap::blockItemId("lead");
				if($leadId !== null){
					$this->addToInventory([$leadId, 1]); //解绳返还,不蒸发
				}
				$this->sendSystemChat("§e已解开拴绳");
			}elseif(isset(self::$leashedBy[$targetEid])){
				$this->sendSystemChat("§e已被其他玩家拴住");
			}else{
				self::$leashedBy[$targetEid] = $this->sessionId;
				$this->consumeHeld(1);
				$this->sendSystemChat("§a已拴上");
			}
			return;
		}
		//剪毛(羊)/挤奶(牛·哞菇)
		if($heldName === "shears" and $entity instanceof \pocketmine\entity\Sheep){
			//剪毛冷却:PE Sheep 无已剪状态,旧代码连点无限刷羊毛
			$last = 0;
			try{ $last = (int)($entity->namedtag->JavaShearedAt ?? 0); }catch(\Throwable $e){}
			if(time() - $last < 120){
				$this->sendSystemChat("§e这只羊的毛还没长回来");
				return;
			}
			try{ $entity->namedtag->JavaShearedAt = new \pocketmine\nbt\tag\IntTag("JavaShearedAt", time()); }catch(\Throwable $e){}
			$woolId = JavaBlockMap::blockItemId("white_wool");
			if($woolId !== null){
				$this->addToInventory([$woolId, mt_rand(1, 3)]);
			}
			return;
		}
		if($heldName === "bucket" and ($entity instanceof \pocketmine\entity\Cow or $entity instanceof \pocketmine\entity\Mooshroom)){
			$last = 0;
			try{ $last = (int)($entity->namedtag->JavaMilkedAt ?? 0); }catch(\Throwable $e){}
			if(time() - $last < 60){
				return;
			}
			try{ $entity->namedtag->JavaMilkedAt = new \pocketmine\nbt\tag\IntTag("JavaMilkedAt", time()); }catch(\Throwable $e){}
			$milkId = JavaBlockMap::blockItemId("milk_bucket");
			if($milkId !== null){
				$this->inventory[36 + $this->heldSlot] = [$milkId, 1];
				$this->sendInventory();
			}
			return;
		}
		//喂食:食物回血(通用),不做繁殖/驯服判定(实体包的 AI/驯服逻辑优先时走其 interact)
		$foods = ["wheat" => 2, "carrot" => 2, "apple" => 4, "sugar" => 1, "bread" => 5, "beetroot" => 2, "potato" => 1, "melon_slice" => 2, "sweet_berries" => 2, "golden_carrot" => 6, "golden_apple" => 10];
		if(isset($foods[$heldName]) and $entity instanceof \pocketmine\entity\Living and $entity->getHealth() < $entity->getMaxHealth()){
			try{
				$entity->setHealth(min($entity->getMaxHealth(), $entity->getHealth() + $foods[$heldName]));
			}catch(\Throwable $e){
			}
			$this->consumeHeld(1);
			return;
		}
		//流浪商人走小交易表;普通村民走村民交易框架(集成裁决:同 windowId=7)
		if($entity instanceof \pocketmine\entity\WanderingTrader){
			$this->openWanderingMerchant($entity);
			return;
		}
		if($entity instanceof \pocketmine\entity\Villager and $entity->isAlive() and !$entity->isBaby()){
			$this->openMerchant($entity);
			return;
		}
		$isMount = $entity instanceof \pocketmine\entity\Boat
			or $entity instanceof \pocketmine\entity\Rideable
			or preg_match('/(Horse|Donkey|Mule|Camel|Llama)$/', $class) === 1;
		//手持箱子右键未挂箱驴/骡:挂箱(消耗 1 箱子)
		if($heldName === "chest"
			and ($entity instanceof \pocketmine\entity\Donkey or $entity instanceof \pocketmine\entity\Mule)
			and !$entity->isChested()){
			$entity->namedtag->Chested = new \pocketmine\nbt\tag\ByteTag("Chested", 1);
			$this->consumeHeld(1);
			$this->sendSystemChat("已挂上箱子,潜行右键打开存储");
			return;
		}
		//潜行右键驴/骡:开箱子存储(马/羊驼无存储)
		if($this->sneaking
			and ($entity instanceof \pocketmine\entity\Donkey or $entity instanceof \pocketmine\entity\Mule)){
			$this->openEntityStorage($entity);
			return;
		}
		if($entity instanceof \pocketmine\entity\AbstractHorse and $this->ridingEid !== $targetEid){
			if(!$entity->isTamed()){
				$this->sendSystemChat("这匹马还没驯服(PE 端右键驯服/喂食)");
				return;
			}
			if(!$entity->hasSaddle()){
				$this->sendSystemChat("需要先装鞍才能骑乘");
				return;
			}
		}
		if(!$isMount){
			return;
		}
		if($this->ridingEid === $targetEid){
			$this->dismountPeEntity();
			return;
		}
		$this->dismountPeEntity();
		$this->mountPeEntity($targetEid);
	}

	/**
	 * vehicle_move:采纳客户端骑乘位置但钳速(防载具瞬移作弊),同步实体与玩家位置。
	 * 马类客户端按 steer_vehicle 输入本地模拟移动并上报;船同理。
	 */
	private function handleVehicleMove(float $x, float $y, float $z, float $yaw){
		if($this->ridingEid === null or !is_finite($x) or !is_finite($y) or !is_finite($z)){
			return;
		}
		$level = $this->level();
		$mount = $level !== null ? $level->getEntity($this->ridingEid) : null;
		if($mount === null or $mount->closed){
			$this->dismountPeEntity();
			return;
		}
		$now = microtime(true);
		$dt = $this->lastVehicleMove > 0.0 ? min(0.25, max(0.0, $now - $this->lastVehicleMove)) : 0.05;
		$this->lastVehicleMove = $now;
		$dx = $x - $mount->x; $dy = $y - $mount->y; $dz = $z - $mount->z;
		$dist = sqrt($dx * $dx + $dy * $dy + $dz * $dz);
		$maxDist = 14.0 * $dt + 0.2; //容忍量不按包给:旧 +1.0/包高频发包可刷千格/秒
		if($dist > $maxDist){
			$scale = $maxDist / $dist;
			$x = $mount->x + $dx * $scale;
			$y = $mount->y + $dy * $scale;
			$z = $mount->z + $dz * $scale;
		}
		if($y < 0 or $y > 140){
			return;
		}
		try{
			$mount->setPositionAndRotation(new \pocketmine\math\Vector3($x, $y, $z), is_finite($yaw) ? $yaw : $mount->yaw, 0);
		}catch(\Throwable $e){
			$mount->x = $x; $mount->y = $y; $mount->z = $z;
		}
		$seat = $mount instanceof \pocketmine\entity\Boat ? 0.4 : 1.4;
		$this->position = [$x, $y + $seat, $z];
		$this->broadcastPeMove();
	}

	/** 拴绳跟随:被拴实体距主人 >4 格时拉向主人,>12 格断绳 */
	private function tickLeash(){
		if(self::$leashedBy === []){
			return;
		}
		$level = $this->level();
		if($level === null){
			return;
		}
		foreach(self::$leashedBy as $eid => $owner){
			if($owner !== $this->sessionId){
				continue;
			}
			$entity = $level->getEntity($eid);
			if($entity === null or $entity->closed){
				unset(self::$leashedBy[$eid]);
				continue;
			}
			$dx = $this->position[0] - $entity->x;
			$dy = $this->position[1] - $entity->y;
			$dz = $this->position[2] - $entity->z;
			$dist = sqrt($dx * $dx + $dz * $dz);
			if($dist > 12.0){
				unset(self::$leashedBy[$eid]);
				$this->sendSystemChat("§e拴绳断了");
				continue;
			}
			if($dist > 4.0){
				$step = min(0.35, ($dist - 3.0) * 0.2);
				try{
					$entity->setPositionAndRotation(
						new \pocketmine\math\Vector3($entity->x + $dx / $dist * $step, $entity->y + max(-0.3, min(0.3, $dy * 0.1)), $entity->z + $dz / $dist * $step),
						rad2deg(atan2(-$dx, $dz)), 0);
				}catch(\Throwable $e){
				}
			}
		}
	}


	/**
	 * 打开工作台(3x3)
	 */
	/**
	 * 锻造台右键(Java 端降级交互,与 PE Smithing::tryUpgrade 同语义):
	 * 手持钻石装备 + 背包扣 1 个下界合金锭 -> 手持换成下界合金真身,
	 * tag(附魔/耐久损耗/自定义名)原样保留。canonical 身份在写回
	 * PE 物品时由 javaNameToPeItem 映射到 1003-1011。
	 */
	private function handleSmithingTable(){
		$heldSlot = 36 + $this->heldSlot;
		$held = $this->inventory[$heldSlot] ?? null;
		$heldName = $held === null ? "" : (JavaBlockMap::itemIdToName($held[0]) ?? "");
		$upgrades = [
			"diamond_sword" => "netherite_sword", "diamond_shovel" => "netherite_shovel",
			"diamond_pickaxe" => "netherite_pickaxe", "diamond_axe" => "netherite_axe",
			"diamond_hoe" => "netherite_hoe", "diamond_helmet" => "netherite_helmet",
			"diamond_chestplate" => "netherite_chestplate",
			"diamond_leggings" => "netherite_leggings", "diamond_boots" => "netherite_boots",
		];
		if(strpos($heldName, "netherite_") === 0){
			$this->sendSystemChat("§e这件装备已经是下界合金了");
			return;
		}
		if(!isset($upgrades[$heldName])){
			$this->sendSystemChat("§e锻造台:手持钻石装备右键,消耗 1 个下界合金锭升级为下界合金装备");
			return;
		}
		$ingotId = JavaBlockMap::blockItemId("netherite_ingot");
		$resultId = JavaBlockMap::blockItemId($upgrades[$heldName]);
		if($ingotId === null or $resultId === null){
			return;
		}
		$ingotSlot = null;
		foreach($this->inventory as $slot => $item){
			if($slot !== $heldSlot and $item !== null and $item[0] === $ingotId and $item[1] > 0){
				$ingotSlot = $slot;
				break;
			}
		}
		if($ingotSlot === null and $this->gamemode !== 1){
			$this->sendSystemChat("§c背包里没有下界合金锭");
			return;
		}
		if($ingotSlot !== null and $this->gamemode !== 1){
			$ingot = $this->inventory[$ingotSlot];
			if($ingot[1] > 1){
				$ingot[1]--;
				$this->inventory[$ingotSlot] = $ingot;
			}else{
				$this->inventory[$ingotSlot] = null;
			}
		}
		$held[0] = $resultId;
		$this->inventory[$heldSlot] = $held;
		$this->sendInventory();
		$this->sendSystemChat("§a升级成功:" . $upgrades[$heldName]);
	}

	// ---- 村民交易(windowId=7,menu type 18 merchant,trade_list 0x27) ----

	private function merchantVillager() : ?\pocketmine\entity\Villager{
		if($this->merchantEid === null){
			return null;
		}
		$level = $this->level();
		$entity = $level !== null ? $level->getEntity($this->merchantEid) : null;
		if($entity instanceof \pocketmine\entity\Villager and !$entity->closed and $entity->isAlive()){
			return $entity;
		}
		return null;
	}

	private function openMerchant(\pocketmine\entity\Villager $villager){
		$dx = $villager->x - $this->position[0];
		$dy = $villager->y - $this->position[1];
		$dz = $villager->z - $this->position[2];
		if($dx * $dx + $dy * $dy + $dz * $dz > 64){
			return; //8 格外不开窗
		}
		$this->closeWindow();
		$this->windowId = 7;
		$this->setWindowOrigin(null, $villager->getId());
		$this->merchantEid = $villager->getId();
		$this->selectedTrade = 0;
		$this->tempSlots[7] = [0 => null, 1 => null];
		$this->carriedItem = null;
		++$this->windowStateId;
		$p = new JavaBinaryStream();
		$p->writeVarInt(7); //windowId
		$p->writeVarInt(18); //menu type: merchant
		$p->writeString(json_encode(["text" => $villager->getProfessionName()], JSON_UNESCAPED_UNICODE));
		$this->sendPacket(0x2d, $p->getBuffer()); //open_window
		$this->sendTradeList();
		$this->sendWindowItems();
	}

	/** trade_list(0x27):windowId, 数量 byte, 每条 offer, 等级/经验/标志 */
	private function sendTradeList(){
		if($this->merchantTrades !== null){
			$this->sendWanderingTradeList(); //流浪商人分支
			return;
		}
		$villager = $this->merchantVillager();
		if($villager === null){
			return;
		}
		$offers = $villager->getOffers();
		$body = new JavaBinaryStream();
		$body->writeVarInt(7);
		$body->writeByte(count($offers));
		foreach($offers as $offer){
			$this->writeSlot($body, self::javaItemOf(\pocketmine\item\Item::get($offer["buy"][0], $offer["buy"][1], $offer["buy"][2])));
			$this->writeSlot($body, self::javaItemOf(\pocketmine\entity\VillagerTrades::sellItem($offer)));
			$this->writeSlot($body, $offer["buy2"] !== null
				? self::javaItemOf(\pocketmine\item\Item::get($offer["buy2"][0], $offer["buy2"][1], $offer["buy2"][2]))
				: null);
			$body->writeBool($offer["disabled"]);
			$body->writeInt($offer["uses"]);
			$body->writeInt($offer["maxUses"]);
			$body->writeInt($offer["xp"]);
			$body->writeInt(0); //specialPrice(声望折扣未做)
			$body->writeFloat(0.05); //priceMultiplier
			$body->writeInt(0); //demand
		}
		$body->writeVarInt($villager->getTradeLevel());
		$body->writeVarInt($villager->getTradeXp());
		$body->writeBool(true); //isRegularVillager
		$body->writeBool(true); //canRestock
		$this->sendPacket(0x27, $body->getBuffer()); //trade_list
	}

	/** 当前选中 offer(offers 数组位置),无效返回 null */
	private function selectedOffer() : ?array{
		$villager = $this->merchantVillager();
		if($villager === null){
			return null;
		}
		$offers = $villager->getOffers();
		return $offers[$this->selectedTrade] ?? null;
	}

	/** 付款槽是否满足某 buy 规格(Java 物品 id + 数量) */
	private function paymentSatisfies(int $paySlot, array $spec) : bool{
		$need = self::javaItemOf(\pocketmine\item\Item::get($spec[0], $spec[1], $spec[2]));
		$have = $this->tempSlots[7][$paySlot] ?? null;
		return $need !== null and $have !== null and $have[0] === $need[0] and $have[1] >= $need[1];
	}

	/** 结果槽内容:付款满足且未售罄时为 sell 物品,否则空 */
	private function merchantResult() : ?array{
		if($this->merchantTrades !== null){
			return $this->wanderingResult(); //流浪商人分支
		}
		$offer = $this->selectedOffer();
		if($offer === null or $offer["disabled"]){
			return null;
		}
		if(!$this->paymentSatisfies(0, $offer["buy"])){
			return null;
		}
		if($offer["buy2"] !== null and !$this->paymentSatisfies(1, $offer["buy2"])){
			return null;
		}
		return self::javaItemOf(\pocketmine\entity\VillagerTrades::sellItem($offer));
	}

	/** select_trade:切换选中条,付款槽退回后按新 offer 自动填付款 */
	private function selectTrade(int $slot){
		if($this->windowId !== 7 or !$this->requireWindowValid()){
			return;
		}
		if($this->merchantTrades !== null){
			$this->handleSelectTrade($slot); //流浪商人分支
			return;
		}
		$villager = $this->merchantVillager();
		if($villager === null){
			return;
		}
		$offers = $villager->getOffers();
		if($slot < 0 or $slot >= count($offers)){
			return;
		}
		$this->selectedTrade = $slot;
		$this->returnTempSlots(7);
		$this->tempSlots[7] = [0 => null, 1 => null];
		$this->fillMerchantPayment();
		++$this->windowStateId;
		$this->sendWindowItems();
	}

	/** 从背包自动填付款槽(原版 select_trade 行为) */
	private function fillMerchantPayment(){
		$offer = $this->selectedOffer();
		if($offer === null or $offer["disabled"]){
			return;
		}
		foreach([[0, $offer["buy"]], [1, $offer["buy2"]]] as [$paySlot, $spec]){
			if($spec === null){
				continue;
			}
			$need = self::javaItemOf(\pocketmine\item\Item::get($spec[0], $spec[1], $spec[2]));
			if($need === null){
				continue;
			}
			$existing = $this->tempSlots[7][$paySlot] ?? null;
			$existingCount = ($existing !== null and $existing[0] === $need[0]) ? $existing[1] : 0;
			$remaining = $need[1] - $existingCount;
			$filled = $existingCount;
			foreach(array_merge(range(36, 44), range(9, 35)) as $i){
				if($remaining <= 0){
					break;
				}
				$item = $this->inventory[$i] ?? null;
				if($item === null or $item[0] !== $need[0] or isset($item[2])){
					continue;
				}
				$take = min($remaining, $item[1]);
				$item[1] -= $take;
				$this->inventory[$i] = $item[1] > 0 ? $item : null;
				$filled += $take;
				$remaining -= $take;
			}
			if($filled > 0){
				$this->tempSlots[7][$paySlot] = [$need[0], $filled];
			}
		}
	}

	/** 点击结果槽成交:$toInventory 为 shift 点击直接入包 */
	private function takeMerchantResult(bool $toInventory){
		if($this->merchantTrades !== null){
			$this->handleMerchantResultClick(); //流浪商人分支(shift 同普通点击)
			return;
		}
		$villager = $this->merchantVillager();
		$offer = $this->selectedOffer();
		$result = $this->merchantResult();
		if($villager === null or $offer === null or $result === null){
			return;
		}
		if(!$toInventory and $this->carriedItem !== null){
			//手上有东西时只允许同类叠加
			if($this->carriedItem[0] !== $result[0] or isset($this->carriedItem[2]) or isset($result[2])
				or $this->carriedItem[1] + $result[1] > 64){
				return;
			}
		}
		//扣付款
		foreach([[0, $offer["buy"]], [1, $offer["buy2"]]] as [$paySlot, $spec]){
			if($spec === null){
				continue;
			}
			$need = self::javaItemOf(\pocketmine\item\Item::get($spec[0], $spec[1], $spec[2]));
			$have = $this->tempSlots[7][$paySlot];
			$have[1] -= $need[1];
			$this->tempSlots[7][$paySlot] = $have[1] > 0 ? $have : null;
		}
		$record = $villager->recordTrade($offer["index"]);
		if($toInventory){
			$this->addToInventory($result);
		}elseif($this->carriedItem === null){
			$this->carriedItem = $result;
		}else{
			$this->carriedItem[1] += $result[1];
		}
		if($record !== null){
			$this->addExp($record["playerXp"]);
			if($record["leveledUp"]){
				$this->sendSystemChat("§6村民升级到 " . $record["level"] . " 级,解锁新交易!");
			}
		}
		//成交后自动补付款(连续交易)并刷新 offer 列表(uses/售罄/等级)
		$this->fillMerchantPayment();
		$this->sendTradeList();
	}

	/** 功能方块菜单:13切石机(menu23) 14织布机(17) 15制图台(22) 16讲台(16) 17信标(8);8=漏斗通用容器 */
	private function openFunctionalWindow(int $windowId, int $menuType, string $title, ?string $pos = null){
		$this->closeWindow();
		$this->setWindowOrigin($pos, null);
		$caps = [13 => 2, 14 => 3, 15 => 3, 16 => 1, 17 => 1];
		$this->tempSlots[$windowId] = array_fill(0, $caps[$windowId], null);
		$this->windowId = $windowId;
		$this->carriedItem = null;
		++$this->windowStateId;
		$p = new JavaBinaryStream();
		$p->writeVarInt($windowId);
		$p->writeVarInt($menuType);
		$p->writeString(json_encode(["text" => $title], JSON_UNESCAPED_UNICODE));
		$this->sendPacket(0x2d, $p->getBuffer()); //open_window
		$this->sendWindowItems();
	}

	/** 切石机/制图台输出预览:输入槽变化时重算(简化配方表) */
	private function refreshFunctionalOutput(){
		if($this->windowId === 13){
			$in = $this->tempSlots[13][0] ?? null;
			$out = null;
			if($in !== null){
				//石材 -> 台阶x2(简化:同 id meta 不变,数量翻倍上限64)
				$out = [$in[0], min(64, $in[1] * 2), $in[2] ?? []];
			}
			$this->tempSlots[13][1] = $out;
		}elseif($this->windowId === 15){
			$map = $this->tempSlots[15][0] ?? null;
			$mat = $this->tempSlots[15][1] ?? null;
			$this->tempSlots[15][2] = ($map !== null and $mat !== null) ? [$map[0], 1, $map[2] ?? []] : null;
		}
	}

	/** 切石机/制图台取输出:按取走数量消耗输入(切石机 1 输入 -> 2 输出,制图台地图+材料各 1) */
	private function takeFunctionalOutput(bool $toInventory){
		$outSlot = $this->windowId === 13 ? 1 : 2;
		$out = $this->tempSlots[$this->windowId][$outSlot] ?? null;
		if($out === null or (int)$out[1] <= 0){
			return;
		}
		$take = (int)$out[1];
		if(!$toInventory and $this->carriedItem !== null){
			if($this->carriedItem[0] !== $out[0] or isset($this->carriedItem[2]) or !empty($out[2])){
				return;
			}
			$take = min($take, 64 - (int)$this->carriedItem[1]);
			if($take <= 0){
				return;
			}
		}
		if($this->windowId === 13){
			$in = $this->tempSlots[13][0] ?? null;
			if($in === null){
				return;
			}
			$consume = (int)ceil($take / 2);
			if($consume > (int)$in[1]){
				return;
			}
			$in[1] -= $consume;
			$this->tempSlots[13][0] = $in[1] > 0 ? $in : null;
		}else{
			foreach([0, 1] as $s){
				$in = $this->tempSlots[15][$s] ?? null;
				if($in === null or (int)$in[1] <= 0){
					return;
				}
			}
			foreach([0, 1] as $s){
				$in = $this->tempSlots[15][$s];
				--$in[1];
				$this->tempSlots[15][$s] = $in[1] > 0 ? $in : null;
			}
			$take = 1;
		}
		$give = !empty($out[2]) ? [(int)$out[0], $take, $out[2]] : [(int)$out[0], $take];
		if($toInventory){
			$this->addToInventory($give);
		}elseif($this->carriedItem === null){
			$this->carriedItem = $give;
		}else{
			$this->carriedItem[1] += $take;
		}
		$this->refreshFunctionalOutput();
	}

	private function openCraftingTable(int $x = 0, int $y = 0, int $z = 0){
		$this->closeWindow(); //旧窗口写回/退回,防物品丢失
		$this->windowId = 1;
		$this->setWindowOrigin("$x,$y,$z", null);
		$this->craftGrid = array_fill(0, 9, null);
		$this->craftResult = null;
		$this->carriedItem = null;
		++$this->windowStateId;
		$p = new JavaBinaryStream();
		$p->writeVarInt(1); //windowId
		$p->writeVarInt(11); //menu type: crafting
		$p->writeString(json_encode(["text" => "Crafting Table"], JSON_UNESCAPED_UNICODE));
		$this->sendPacket(0x2d, $p->getBuffer()); //open_window
		$this->sendWindowItems();
	}

	/**
	 * 关闭当前窗口,网格里的物品退回背包
	 */
	private function closeWindow(){
		if($this->windowId === 2){
			$this->flushFurnaces(); //熔炉合并写回 + 释放锁(关窗后由 PE tile 继续熔炼)
		}
		if($this->windowId === 3){
			$this->saveChest(); //箱子内容写回 PE tile
		}
		if($this->windowId === 4){
			$this->saveBrewingStand(); //酿造台内容写回 PE tile
			$this->brewPos = null;
		}
		if($this->windowId === 5 or $this->windowId === 6 or $this->windowId === 7){
			$this->returnTempSlots($this->windowId); //附魔台/铁砧/交易付款槽退回
		}
		if($this->windowId === 7){
			$this->merchantEid = null;
		}
		if($this->windowId === 8){
			$this->saveGeneric(); //漏斗/发射器/投掷器/驴箱写回
			if($this->genericEntityEid !== null){
				$this->releaseContainerLock("entity:" . $this->genericEntityEid);
			}
		}
		if($this->windowId === 7){
			$this->returnTempSlots(7); //商人付款槽退回,防复制/蒸发
			$this->merchantTrades = null;
			$this->merchantEntityEid = null;
		}
		if($this->windowId >= 13 and $this->windowId <= 17){
			//输出槽(切石机1/制图台2)是预览,关窗不退回防复制
			if($this->windowId === 13 and isset($this->tempSlots[13][1])){
				$this->tempSlots[13][1] = null;
			}
			if($this->windowId === 15 and isset($this->tempSlots[15][2])){
				$this->tempSlots[15][2] = null;
			}
			$this->returnTempSlots($this->windowId);
		}
		//合成网格/carried 无论当前窗口是背包(0,2x2 网格)还是容器窗口都要退回,
		//否则从背包界面打开箱子/工作台时网格与手持物品被重置蒸发
		foreach($this->craftGrid as $item){
			if($item !== null){
				$this->addToInventory($item);
			}
		}
		if($this->carriedItem !== null){
			$this->addToInventory($this->carriedItem); //windowId=0时也不蒸发
			$this->carriedItem = null;
		}
		if($this->windowId !== 0){
			$body = new JavaBinaryStream();
			$body->writeUByte($this->windowId);
			$this->sendPacket(0x10, $body->getBuffer()); //close_window(clientbound)
		}
		$this->windowId = 0;
		$this->setWindowOrigin(null, null);
		$this->craftGrid = array_fill(0, 9, null);
		$this->craftResult = null;
		$this->carriedItem = null;
		++$this->windowStateId;
		$this->sendInventory();
	}

	/**
	 * 通用入包(不依赖 Java 名称):先叠加后找空位
	 */
	private function addToInventory(array $item){
		$id = (int)$item[0];
		$count = (int)$item[1];
		if($id <= 0 or $count <= 0){
			return;
		}
		$tag = $item[2] ?? null;
		$order = array_merge(range(36, 44), range(9, 35));
		//先叠加到已有同类无 NBT 堆叠
		if($tag === null){
			foreach($order as $i){
				if(isset($this->inventory[$i]) and $this->inventory[$i][0] === $id and $this->inventory[$i][1] < 64 and !isset($this->inventory[$i][2])){
					$move = min($count, 64 - $this->inventory[$i][1]);
					$this->inventory[$i][1] += $move;
					$count -= $move;
					if($count <= 0){
						$this->sendWindowItemsIfOpen();
						return;
					}
				}
			}
		}
		//再找空位,按 64 拆分;NBT 物品整组保留 tag 不拆不叠
		foreach($order as $i){
			if(!isset($this->inventory[$i])){
				$put = $tag !== null ? $count : min(64, $count);
				$this->inventory[$i] = $tag !== null ? [$id, $put, $tag] : [$id, $put];
				$count -= $put;
				if($count <= 0){
					$this->sendWindowItemsIfOpen();
					return;
				}
			}
		}
		//背包满:剩余掉到脚下(PE 单一权威掉落),不蒸发
		if($count > 0){
			$level = $this->level();
			$peItem = self::javaToPeItem($tag !== null ? [$id, $count, $tag] : [$id, $count]);
			if($level !== null and $peItem->getId() !== 0){
				try{
					$level->dropItem(new \pocketmine\math\Vector3($this->position[0], $this->position[1] + 0.5, $this->position[2]), $peItem, null, 10);
				}catch(\Throwable $e){
				}
			}
		}
		$this->sendWindowItemsIfOpen();
	}

	private function sendWindowItemsIfOpen(){
		if($this->windowId !== 0){
			++$this->windowStateId;
			$this->sendWindowItems();
		}else{
			$this->sendInventory();
		}
	}

	/**
	 * 重新计算合成结果
	 */
	private function recomputeCraftResult(){
		$size = $this->windowId === 1 ? 3 : 2;
		$this->craftResult = JavaCrafting::match($this->craftGrid, $size);
		if(getenv("GENISYS_JAVA_DEBUG") === "1"){
			Server::getInstance()->getLogger()->info("[Java][craft] size=$size grid=" . json_encode($this->craftGrid) . " result=" . json_encode($this->craftResult));
		}
	}

	/**
	 * 消耗网格每格 1 个
	 */
	private function consumeCraftGrid(int $size){
		for($i = 0; $i < $size * $size; ++$i){
			if(isset($this->craftGrid[$i]) and $this->craftGrid[$i] !== null){
				--$this->craftGrid[$i][1];
				if($this->craftGrid[$i][1] <= 0){
					$this->craftGrid[$i] = null;
				}
			}
		}
	}

	/**
	 * window_click(0x0b):基础左/右键;shift 暂按左键处理
	 */
	private function handleWindowClick(int $windowId, int $stateId, int $slot, int $mouseButton, int $mode, JavaBinaryStream $s){
		if(getenv("GENISYS_JAVA_DEBUG") === "1"){
			Server::getInstance()->getLogger()->info("[Java][click] win=$windowId state=$stateId slot=$slot mouse=$mouseButton mode=$mode carried=" . json_encode($this->carriedItem) . " result=" . json_encode($this->craftResult));
		}
		if($windowId !== $this->windowId){
			return;
		}
		if(!$this->requireWindowValid()){
			return; //超距/原点失效:已关窗写回,本次点击作废
		}
		//跳过 changedSlots,再读客户端 carried(仅用于诊断;以服务端状态为准)
		$count = $s->readVarInt();
		if($count < 0 or $count > 128){
			throw new \RuntimeException("bad changedSlots count $count");
		}
		for($i = 0; $i < $count; ++$i){
			$s->readShort();
			$this->readSlot($s);
		}
		$clientCarried = $this->readSlot($s);

		if($slot === -999){
			//q 键丢弃:carried 落地为掉落物(PE 世界同步可见),不能凭空消失
			if($this->carriedItem !== null){
				$level = $this->level();
				if($level !== null){
					$peItem = self::javaToPeItem($this->carriedItem);
					if($peItem !== null and $peItem->getId() !== 0){
						try{
							$level->dropItem(new \pocketmine\math\Vector3($this->position[0], $this->position[1] - 0.5, $this->position[2]), $peItem, null, 10);
						}catch(\Throwable $e){
						}
					}
				}
				$this->carriedItem = null;
			}
			$this->finishWindowClick();
			return;
		}
		if($mode < 0 or $mode > 1){
			//未实现的点击模式(数字键/中键/丢弃/拖拽/双击)不按普通点击处理,防状态错位
			$this->finishWindowClick();
			return;
		}
		//越界槽位直接忽略,防 carried 被写入不存在的槽位蒸发
		if($slot < 0 or $slot >= $this->windowSlotCount()){
			$this->finishWindowClick();
			return;
		}
		//盔甲槽(5-8)只接受对应部位装备;副手(45)任意物品可放
		if($this->windowId === 0 and $slot >= 5 and $slot <= 8 and $this->carriedItem !== null){
			$carriedName = JavaBlockMap::itemIdToName($this->carriedItem[0]) ?? "";
			$want = [5 => "_helmet", 6 => "_chestplate", 7 => "_leggings", 8 => "_boots"][$slot];
			$okArmor = substr($carriedName, -strlen($want)) === $want
				or ($slot === 5 and ($carriedName === "carved_pumpkin" or substr($carriedName, -5) === "_head" or substr($carriedName, -6) === "_skull"))
				or ($slot === 6 and $carriedName === "elytra");
			if(!$okArmor){
				$this->finishWindowClick();
				return;
			}
		}

		if($this->windowId === 6 and $slot === 2){
			//铁砧输出:只处理 1 件输入(带改名/附魔书合并),余量留在输入槽
			$input = $this->tempSlots[6][0] ?? null;
			$book = $this->tempSlots[6][1] ?? null;
			$bookId = JavaBlockMap::blockItemId("enchanted_book");
			$isBook = $book !== null and $bookId !== null and $book[0] === $bookId and !empty($book[2]["ench"]);
			//先算可合并附魔:适用且不与现有/彼此冲突的才并入;全不可用则不耗书不收费
			$mergeEnch = [];
			if($input !== null and $isBook){
				$peInput = self::javaToPeItem($input);
				$isEnchantedBookInput = JavaBlockMap::itemIdToName((int)$input[0]) === "enchanted_book";
				$existingPe = [];
				foreach($input[2]["ench"] ?? [] as $e){
					$peId = JavaBlockMap::javaEnchToPe((string)$e[0]);
					if($peId !== null){
						$existingPe[] = $peId;
					}
				}
				foreach($book[2]["ench"] as $e){
					$peEnchId = JavaBlockMap::javaEnchToPe((string)$e[0]);
					if($peEnchId === null){
						continue;
					}
					if(!$isEnchantedBookInput and !self::enchantApplicable($peInput, $peEnchId)){
						continue; //不适用(如锋利上镐子):跳过
					}
					$conflict = false;
					foreach(array_merge($existingPe, array_column($mergeEnch, 2)) as $prev){
						if($prev !== $peEnchId and self::enchantsConflict($peEnchId, $prev)){
							$conflict = true;
							break;
						}
					}
					if(!$conflict){
						$mergeEnch[] = [$e[0], (int)$e[1], $peEnchId];
					}
				}
			}
			if($mergeEnch !== [] and $this->gamemode !== 1 and $this->exp < 20){
				$this->sendSystemChat("经验不足:附魔书合并需要 1 级经验");
				$this->finishWindowClick();
				return;
			}
			if($input !== null and $this->carriedItem === null){
				$tag = $input[2] ?? [];
				if($mergeEnch !== []){
					$ench = [];
					foreach($tag["ench"] ?? [] as $e){
						$ench[$e[0]] = (int)$e[1];
					}
					foreach($mergeEnch as $e){
						$lvl = $e[1];
						if(isset($ench[$e[0]])){
							$lvl = $ench[$e[0]] === $lvl ? $lvl + 1 : max($ench[$e[0]], $lvl);
						}
						$lvl = min($lvl, \pocketmine\item\enchantment\Enchantment::getEnchantMaxLevel($e[2]));
						$ench[$e[0]] = max(1, $lvl);
					}
					$tag["ench"] = [];
					foreach($ench as $enchId => $lvl){
						$tag["ench"][] = [$enchId, $lvl];
					}
					//书只耗 1 本,余量留在材料槽
					$bookRest = $book;
					--$bookRest[1];
					$this->tempSlots[6][1] = $bookRest[1] > 0 ? $bookRest : null;
					if($this->gamemode !== 1){
						$this->addExp(-20); //合并费用(本服 20 exp = 1 级;改名仍免费)
					}
				}
				if($this->anvilName !== null and $this->anvilName !== ""){
					$tag["name"] = $this->anvilName;
				}
				$out = $tag !== [] ? [$input[0], 1, $tag] : [$input[0], 1];
				$this->carriedItem = $out;
				//输入余量留在槽 0,不整组结算
				if((int)$input[1] > 1){
					$rest = $input;
					$rest[1] = (int)$input[1] - 1;
					$this->tempSlots[6][0] = $rest;
				}else{
					$this->tempSlots[6][0] = null;
				}
				$this->anvilName = null;
			}
			$this->finishWindowClick();
			return;
		}

		if($this->windowId === 7 and $slot === 2){
			//村民交易结果槽:校验付款 -> 扣付款 -> 给货 -> 记录交易
			$this->takeMerchantResult($mode === 1);
			$this->finishWindowClick();
			return;
		}

		if(($this->windowId === 13 and $slot === 1) or ($this->windowId === 15 and $slot === 2)){
			//切石机/制图台输出槽是预览:取货必须消耗输入,否则通用点击可无限复制
			$this->takeFunctionalOutput($mode === 1);
			$this->finishWindowClick();
			return;
		}

		if($this->windowId === 3 and $this->chestIsShulker and $slot < count($this->chestGrid ?? []) and $this->carriedItem !== null){
			$carriedName = JavaBlockMap::itemIdToName((int)$this->carriedItem[0]) ?? "";
			if($carriedName === "shulker_box" or substr($carriedName, -12) === "_shulker_box"){
				$this->finishWindowClick(); //潜影盒不得嵌套潜影盒
				return;
			}
		}
		if($this->windowId === 3 or $this->windowId === 4 or $this->windowId === 5 or $this->windowId === 6 or $this->windowId === 7 or $this->windowId === 8 or ($this->windowId >= 13 and $this->windowId <= 17)){
			//箱子/酿造台/附魔台/铁砧/交易付款槽:通用点击
			$current = $this->getWindowSlot($slot);
			if($current === null){
				if($this->carriedItem !== null){
					$this->setWindowSlot($slot, $this->carriedItem);
					$this->carriedItem = null;
				}
			}elseif($this->carriedItem === null){
				$this->carriedItem = $current;
				$this->setWindowSlot($slot, null);
			}elseif($this->carriedItem[0] === $current[0] and $current[1] < 64 and !isset($current[2]) and !isset($this->carriedItem[2])){
				$move = min($this->carriedItem[1], 64 - $current[1]);
				$current[1] += $move;
				$this->carriedItem[1] -= $move;
				if($this->carriedItem[1] <= 0) $this->carriedItem = null;
				$this->setWindowSlot($slot, $current);
			}else{
				//交换
				$this->setWindowSlot($slot, $this->carriedItem);
				$this->carriedItem = $current;
			}
			$this->finishWindowClick();
			return;
		}

		$size = $this->windowId === 1 ? 3 : 2;
		$current = $this->getWindowSlot($slot);

		if($this->windowId === 2){
			//熔炉:0 输入 / 1 燃料 / 2 输出(只能取出)
			if($slot === 2){
				if($current !== null){
					if($this->carriedItem === null){
						$this->carriedItem = $current;
						$this->setWindowSlot(2, null);
					}elseif($this->carriedItem[0] === $current[0] and $this->carriedItem[1] + $current[1] <= 64 and !isset($this->carriedItem[2]) and !isset($current[2])){
						$this->carriedItem[1] += $current[1];
						$this->setWindowSlot(2, null);
					}
				}
				$this->finishWindowClick();
				return;
			}
			//输入/燃料/背包走通用点击
			if($current === null){
				if($this->carriedItem !== null){
					$this->setWindowSlot($slot, $this->carriedItem);
					$this->carriedItem = null;
				}
			}elseif($this->carriedItem === null){
				$this->carriedItem = $current;
				$this->setWindowSlot($slot, null);
			}elseif($this->carriedItem[0] === $current[0] and $current[1] < 64 and !isset($current[2]) and !isset($this->carriedItem[2])){
				$move = min($this->carriedItem[1], 64 - $current[1]);
				$current[1] += $move;
				$this->carriedItem[1] -= $move;
				if($this->carriedItem[1] <= 0) $this->carriedItem = null;
				$this->setWindowSlot($slot, $current);
			}else{
				$this->setWindowSlot($slot, $this->carriedItem);
				$this->carriedItem = $current;
			}
			$this->finishWindowClick();
			return;
		}

		if($slot === 0){
			//取合成结果
			if($this->craftResult !== null){
				$res = $this->craftResult;
				if($this->carriedItem === null){
					$this->carriedItem = [$res[0], $res[1]];
					$this->consumeCraftGrid($size);
				}elseif($this->carriedItem[0] === $res[0] and $this->carriedItem[1] + $res[1] <= 64 and !isset($this->carriedItem[2])){
					$this->carriedItem[1] += $res[1];
					$this->consumeCraftGrid($size);
				}
			}
			$this->finishWindowClick();
			return;
		}

		if($mode === 0 and $mouseButton === 1){
			//右键:空槽放一个 / 有物品拆半或叠加一个
			if($current === null){
				if($this->carriedItem !== null){
					$this->setWindowSlot($slot, isset($this->carriedItem[2]) ? [$this->carriedItem[0], 1, $this->carriedItem[2]] : [$this->carriedItem[0], 1]);
					--$this->carriedItem[1];
					if($this->carriedItem[1] <= 0){
						$this->carriedItem = null;
					}
				}
			}elseif($this->carriedItem === null){
				if(isset($current[2])){
					//NBT 物品(附魔/命名)不可拆半,整组拿起
					$this->carriedItem = $current;
					$this->setWindowSlot($slot, null);
					$this->finishWindowClick();
					return;
				}
				$half = (int)ceil($current[1] / 2);
				$this->carriedItem = [$current[0], $half];
				$current[1] -= $half;
				$this->setWindowSlot($slot, $current[1] > 0 ? $current : null);
			}elseif($this->carriedItem[0] === $current[0] and $current[1] < 64 and !isset($current[2]) and !isset($this->carriedItem[2])){
				++$current[1];
				--$this->carriedItem[1];
				if($this->carriedItem[1] <= 0){
					$this->carriedItem = null;
				}
				$this->setWindowSlot($slot, $current);
			}
			$this->finishWindowClick();
			return;
		}

		if($current === null){
			if($this->carriedItem !== null){
				$this->setWindowSlot($slot, $this->carriedItem);
				$this->carriedItem = null;
			}
		}elseif($this->carriedItem === null){
			$this->carriedItem = $current;
			$this->setWindowSlot($slot, null);
		}elseif($this->carriedItem[0] === $current[0] and $current[1] < 64 and !isset($current[2]) and !isset($this->carriedItem[2])){
			$move = min($this->carriedItem[1], 64 - $current[1]);
			$current[1] += $move;
			$this->carriedItem[1] -= $move;
			if($this->carriedItem[1] <= 0){
				$this->carriedItem = null;
			}
			$this->setWindowSlot($slot, $current);
		}else{
			//交换
			$this->setWindowSlot($slot, $this->carriedItem);
			$this->carriedItem = $current;
		}
		$this->finishWindowClick();
	}

	private function finishWindowClick(){
		if($this->windowId === 2 and $this->furnacePos !== null){
			$this->syncFurnaceState($this->furnacePos); //点击改动立即合并同步到 tile
		}
		if($this->windowId !== 2){
			$this->recomputeCraftResult();
		}
		++$this->windowStateId;
		$this->sendWindowItems();
	}

	/**
	 * 打开熔炉窗口(menu type 13,39 槽:0 输入/1 燃料/2 输出/3-29 主背包/30-38 快捷栏)
	 */
	private function openFurnace(int $x, int $y, int $z) : bool{
		$level = $this->level();
		if($level === null or !$this->canInteractAt($x, $y, $z)){
			return false;
		}
		$tile = $level->getTile(new \pocketmine\math\Vector3($x, $y, $z));
		if(!($tile instanceof \pocketmine\tile\Furnace) or $tile->closed or self::hasPeViewer($tile)){
			return false;
		}
		$key = "$x,$y,$z";
		if(isset(self::$containerLocks[$key]) and self::$containerLocks[$key] !== $this->sessionId){
			return false;
		}
		$this->closeWindow(); //旧窗口写回/退回,防物品丢失
		if(!$this->acquireContainerLock($key)){
			return false;
		}
		if(!isset($this->furnaces[$key])){
			$this->furnaces[$key] = [
				"input" => null, "fuel" => null, "output" => null,
				"burn" => 0, "maxBurn" => 0, "cook" => 0,
				"synced" => ["input" => null, "fuel" => null, "output" => null],
			];
			//从 PE tile 读入已有内容(PE 玩家放的煤/矿)
			try{
				foreach($tile->getRealInventory()->getContents() as $slot => $item){
					$j = self::javaItemOf($item);
					if($j !== null){
						$this->furnaces[$key][["input", "fuel", "output"][(int)$slot] ?? "input"] = $j;
					}
				}
			}catch(\Throwable $e){
			}
			$this->furnaces[$key]["synced"] = [
				"input" => $this->furnaces[$key]["input"],
				"fuel" => $this->furnaces[$key]["fuel"],
				"output" => $this->furnaces[$key]["output"],
			];
		}
		$this->windowId = 2;
		$this->setWindowOrigin($key, null);
		$this->furnacePos = $key;
		$this->carriedItem = null;
		++$this->windowStateId;
		$p = new JavaBinaryStream();
		$p->writeVarInt(2); //windowId
		$p->writeVarInt(13); //menu type: furnace
		$p->writeString(json_encode(["text" => "Furnace"], JSON_UNESCAPED_UNICODE));
		$this->sendPacket(0x2d, $p->getBuffer()); //open_window
		$this->sendWindowItems();
		return true;
	}

	/**
	 * 熔炉状态与 PE tile 逐格合并同步(与 mergeContainerSave 同策略):
	 * 本会话未改的格子采纳 tile 现值(PE 玩家取放不被回滚);
	 * 改过且 tile 未变的格子写回;双方都改的格子 tile 优先,放入物退回背包。
	 * 注:PE tile 自身 onUpdate 熔炼与 Java 状态机并行的问题无法在此完全消除
	 * (PE 认识的配方仍可能双熔),锁只防 Java 会话间互斥。
	 */
	private function syncFurnaceState(string $key){
		if(!isset($this->furnaces[$key])){
			return;
		}
		$level = $this->level();
		if($level === null){
			return;
		}
		list($fx, $fy, $fz) = explode(",", $key);
		$tile = $level->getTile(new \pocketmine\math\Vector3((int)$fx, (int)$fy, (int)$fz));
		if(!($tile instanceof \pocketmine\tile\Furnace) or $tile->closed){
			return;
		}
		$state = &$this->furnaces[$key];
		if(!isset($state["synced"]) or !is_array($state["synced"])){
			$state["synced"] = ["input" => $state["input"], "fuel" => $state["fuel"], "output" => $state["output"]];
		}
		try{
			$inv = $tile->getRealInventory();
			foreach(["input" => 0, "fuel" => 1, "output" => 2] as $g => $slotIdx){
				$snap = $state["synced"][$g] ?? null;
				$ours = $state[$g];
				$currentPe = $inv->getItem($slotIdx);
				$tileOccupied = $currentPe !== null and $currentPe->getId() !== 0 and $currentPe->getCount() > 0;
				$currentJava = $tileOccupied ? self::javaItemOf($currentPe) : null;
				if(self::sameJavaSlot($ours, $snap)){
					$state[$g] = $currentJava; //未改:采纳 tile 现值
					continue;
				}
				$externalChanged = $tileOccupied !== ($snap !== null)
					or ($tileOccupied and $currentJava === null)
					or !self::sameJavaSlot($currentJava, $snap);
				if($externalChanged and !self::sameJavaSlot($ours, $currentJava)){
					if($ours !== null){
						$this->addToInventory($ours);
					}
					$state[$g] = $currentJava;
					continue;
				}
				$inv->setItem($slotIdx, $ours !== null ? self::javaToPeItem($ours) : \pocketmine\item\Item::get(0, 0, 0));
			}
		}catch(\Throwable $e){
		}
		$state["synced"] = ["input" => $state["input"], "fuel" => $state["fuel"], "output" => $state["output"]];
		unset($state);
	}

	/**
	 * 关闭/断线时把全部熔炉状态合并写回并释放锁
	 */
	private function flushFurnaces(){
		foreach(array_keys($this->furnaces) as $key){
			$this->syncFurnaceState($key);
			$this->releaseContainerLock($key);
		}
		$this->furnaces = [];
		$this->furnacePos = null;
	}

	/**
	 * 熔炼产物(Java 物品名)
	 */
	private function smeltResult(int $itemId) : ?array{
		$name = JavaBlockMap::itemIdToName($itemId);
		if($name === null){
			return null;
		}
		static $map = [
			"raw_iron" => "iron_ingot", "raw_gold" => "gold_ingot", "raw_copper" => "copper_ingot",
			"iron_ore" => "iron_ingot", "gold_ore" => "gold_ingot", "copper_ore" => "copper_ingot",
			"diamond_ore" => "diamond", "coal_ore" => "coal", "emerald_ore" => "emerald",
			"redstone_ore" => "redstone", "lapis_ore" => "lapis_lazuli",
			"sand" => "glass", "red_sand" => "glass", "cobblestone" => "stone",
			"clay_ball" => "brick", "porkchop" => "cooked_porkchop", "beef" => "cooked_beef",
			"chicken" => "cooked_chicken", "mutton" => "cooked_mutton", "cod" => "cooked_cod",
			"salmon" => "cooked_salmon", "potato" => "baked_potato", "kelp" => "dried_kelp",
			"oak_log" => "charcoal", "spruce_log" => "charcoal", "birch_log" => "charcoal",
			"jungle_log" => "charcoal", "acacia_log" => "charcoal", "dark_oak_log" => "charcoal",
			"netherrack" => "nether_brick",
		];
		if(!isset($map[$name])){
			return null;
		}
		$out = JavaBlockMap::blockItemId($map[$name]);
		return $out === null ? null : [$out, 1];
	}

	/**
	 * 燃料燃烧时间(ticks)
	 */
	private function fuelTicks(int $itemId) : int{
		$name = JavaBlockMap::itemIdToName($itemId);
		if($name === null){
			return 0;
		}
		static $map = [
			"coal" => 1600, "charcoal" => 1600, "coal_block" => 16000,
			"oak_planks" => 300, "spruce_planks" => 300, "birch_planks" => 300,
			"jungle_planks" => 300, "acacia_planks" => 300, "dark_oak_planks" => 300,
			"oak_log" => 300, "spruce_log" => 300, "birch_log" => 300,
			"jungle_log" => 300, "acacia_log" => 300, "dark_oak_log" => 300,
			"stick" => 100, "lava_bucket" => 20000, "blaze_rod" => 2400,
			"crafting_table" => 300, "chest" => 300, "bookshelf" => 300,
		];
		return $map[$name] ?? 0;
	}

	/**
	 * 每 tick 推进所有熔炉
	 */
	private function tickFurnaces(){
		$changed = [];
		foreach($this->furnaces as $key => &$state){
			$input = $state["input"];
			$result = $input !== null ? $this->smeltResult((int)$input[0]) : null;
			$canOutput = $result !== null and ($state["output"] === null
				or ($state["output"][0] === $result[0] and $state["output"][1] + $result[1] <= 64));
			if($result === null or !$canOutput){
				$state["cook"] = 0;
				$state["burn"] = max(0, $state["burn"] - 1);
				if($state["burn"] <= 0) $state["maxBurn"] = 0;
				continue;
			}
			if($state["burn"] <= 0){
				if($state["fuel"] !== null){
					$ticks = $this->fuelTicks((int)$state["fuel"][0]);
					if($ticks > 0){
						$wasLavaBucket = JavaBlockMap::itemIdToName((int)$state["fuel"][0]) === "lava_bucket";
						--$state["fuel"][1];
						if($state["fuel"][1] <= 0){
							$bucketId = $wasLavaBucket ? JavaBlockMap::blockItemId("bucket") : null;
							$state["fuel"] = $bucketId !== null ? [$bucketId, 1] : null;
						}
						$state["burn"] = $ticks;
						$state["maxBurn"] = $ticks;
					}
				}
			}
			if($state["burn"] > 0){
				--$state["burn"];
				++$state["cook"];
				if($state["cook"] >= 200){
					$state["cook"] = 0;
					if($state["output"] === null){
						$state["output"] = [$result[0], $result[1]];
					}else{
						$state["output"][1] += $result[1];
					}
					--$state["input"][1];
					if($state["input"][1] <= 0) $state["input"] = null;
				}
				$changed[$key] = true;
			}
			if($state["burn"] <= 0) $state["maxBurn"] = 0;
		}
		unset($state);
		//熔炉状态与 PE tile 逐格合并同步;1 秒一次(不再整表覆盖回滚 PE 取放)
		if(++$this->furnaceSaveTick % 20 === 0 and $this->furnaces !== []){
			$level = $this->level();
			if($level !== null){
				foreach(array_keys($this->furnaces) as $key){
					list($fx, $fy, $fz) = explode(",", $key);
					$bid = $level->getBlockIdAt((int)$fx, (int)$fy, (int)$fz);
					if($bid !== 61 and $bid !== 62){
						//熔炉被挖掉:已同步到 tile 的物品随破坏走 PE 掉落,
						//只退回尚未同步的改动,防复制
						$fstate = $this->furnaces[$key];
						foreach(["input", "fuel", "output"] as $g){
							if($fstate[$g] !== null and !self::sameJavaSlot($fstate[$g], $fstate["synced"][$g] ?? null)){
								$this->addToInventory($fstate[$g]);
							}
						}
						unset($this->furnaces[$key]);
						$this->releaseContainerLock($key);
						if($this->furnacePos === $key){
							$this->furnacePos = null;
							$this->closeWindow();
						}
						continue;
					}
					$this->syncFurnaceState($key);
				}
			}
		}
		//只刷新当前打开的熔炉窗口(每 5 tick 一次,避免刷屏)
		if($this->windowId === 2 and $this->furnacePos !== null and isset($changed[$this->furnacePos]) and (++$this->furnaceUpdateTick % 5 === 0)){
			$state = $this->furnaces[$this->furnacePos];
			$this->windowStateId++;
			$this->sendWindowItems();
			$p = new JavaBinaryStream();
			$p->writeUByte(2);
			$p->writeShort(0);
			$p->writeShort((int)$state["cook"]);
			$this->sendPacket(0x12, $p->getBuffer()); //craft_progress_bar
			$p = new JavaBinaryStream();
			$p->writeUByte(2);
			$p->writeShort(1);
			$p->writeShort((int)$state["burn"]);
			$this->sendPacket(0x12, $p->getBuffer());
		}
	}

	/**
	 * 全量同步物品栏(window_items 0x11):46 槽 + carried
	 */
	private function sendInventory(){
		++$this->windowStateId;
		$body = new JavaBinaryStream();
		$body->writeUByte(0); //window 0(player)
		$body->writeVarInt($this->windowStateId); //state id 递增,客户端判新
		$body->writeVarInt(46);
		for($i = 0; $i < 46; ++$i){
			$this->writeSlot($body, $this->inventory[$i] ?? null);
		}
		$this->writeSlot($body, null); //carried
		$this->sendPacket(0x11, $body->getBuffer());
	}

	/**
	 * 写单个 slot:present bool + varint itemId + byte count + 无NBT标记
	 */
	private function writeSlot(JavaBinaryStream $body, $item){
		if($item === null){
			$body->writeBool(false);
			return;
		}
		$body->writeBool(true);
		$body->writeVarInt($item[0]);
		$body->writeByte($item[1]);
		//可选 NBT:$item[2] = ["ench" => [[javaId, lvl], ...], "name" => "..."](铁砧改名/附魔台)
		$tag = $item[2] ?? null;
		if($tag === null or (empty($tag["ench"]) and empty($tag["name"]) and empty($tag["damage"])
			and empty($tag["shulker"]) and empty($tag["flight"]) and empty($tag["charged"]))){
			$body->writeByte(0); //optionalNbt 的无NBT标记(TAG_End)
			return;
		}
		$nbt = [];
		if(!empty($tag["ench"])){
			$ench = [];
			foreach($tag["ench"] as $e){
				$ench[] = ["id" => JavaNbt::str($e[0]), "lvl" => JavaNbt::s($e[1])];
			}
			$enchField = JavaBlockMap::itemIdToName($item[0]) === "enchanted_book" ? "StoredEnchantments" : "Enchantments";
			$nbt[$enchField] = JavaNbt::lst(JavaNbt::T_COMPOUND, $ench); //1.19.2 字段名,1.20.5 才改;附魔书用 StoredEnchantments
			$nbt["RepairCost"] = JavaNbt::i(1);
		}
		if(!empty($tag["damage"])){
			$nbt["Damage"] = JavaNbt::i((int)$tag["damage"]); //耐久损耗(修补附魔用)
		}
		if(!empty($tag["name"])){
			$json = json_encode(["text" => $tag["name"]], JSON_UNESCAPED_UNICODE);
			$nbt["display"] = ["Name" => JavaNbt::str($json === false ? "" : $json)];
		}
		$body->put(JavaNbt::writeRoot($nbt));
	}

	public function __construct(JavaInterface $interface, int $sessionId, string $ip, int $port){
		$this->interface = $interface;
		$this->sessionId = $sessionId;
		$this->ip = $ip;
		$this->port = $port;
		$this->decoder = new JavaFrameDecoder();
		$this->decoder->setAllowThresholdSwitch(false); //服务端阈值只由登录流程设定
		$this->loaderId = Level::generateChunkLoaderId($this);
		$this->entityId = 0x100000 + $sessionId;
	}

	public function getSessionId() : int{
		return $this->sessionId;
	}

	public function getPeEntityId() : int{
		return $this->peEntityId;
	}

	public function getIp() : string{
		return $this->ip;
	}

	public function getPort() : int{
		return $this->port;
	}

	public function getUsername(){
		return $this->username;
	}

	public function getState() : int{
		return $this->state;
	}

	public function isClosed() : bool{
		return $this->closed;
	}

	public function getEntityId() : int{
		return $this->entityId;
	}

	public function getOfflineUuid() : string{
		return $this->offlineUuid;
	}

	public function receive(string $bytes){
		if($this->closed){
			return;
		}
		try{
			$handled = 0;
			foreach($this->decoder->push($bytes) as $packet){
				if($this->closed){
					break; //同批后续包不得在已关闭会话上继续执行
				}
				if(++$handled > 256){
					$this->disconnect("Too many packets");
					break;
				}
				$id = (int)$packet[0];
				$len = strlen((string)$packet[1]);
				Server::getInstance()->getLogger()->debug("[Java][rx] {$this->username} state={$this->state} id=0x" . dechex($id) . " len=$len");
				$this->handlePacket($id, (string)$packet[1]);
			}
		}catch(\Throwable $e){
			Server::getInstance()->getLogger()->error("[Java][rx-error] {$this->username}: " . get_class($e) . ": " . $e->getMessage() . " @ " . $e->getFile() . ":" . $e->getLine());
			Server::getInstance()->getLogger()->logException($e);
			$this->disconnect("Protocol error: " . $e->getMessage());
		}
	}

	/**
	 * 每个服务器 tick 调用:KeepAlive 心跳 + 世界跟随
	 */
	public function tick(){
		if($this->closed){
			return;
		}
		//入站背压续排:单批封顶后缓冲里凑齐的余帧每 tick 再解一批,不等新数据到达
		if($this->decoder->hasPending()){
			$this->receive("");
			if($this->closed){
				return;
			}
		}
		if($this->state !== self::STATE_PLAY){
			return;
		}
		if(++$this->tickCount % 6000 === 0){
			$this->savePlayerData(); //每 5 分钟周期保存,缩小崩溃丢失窗口
		}
		if(!empty($this->pendingForms)){
			$nowF = microtime(true);
			foreach($this->pendingForms as $fid => $pending){
				if($nowF > $pending["expires"]){
					unset($this->pendingForms[$fid]);
					$this->sendSystemChat("[表单] 已超时取消");
					$pending["form"]->handleResponse($this, null);
				}
			}
		}
		if($this->windowId !== 0 and !$this->windowStillValid()){
			$this->closeWindow(); //超距/原点实体死亡/容器被挖:关窗写回,防远程操作
		}
		$this->tickBrewing();
		$this->tickWorld();
		$this->tickEndPortal();
		$this->tickCommandEffects();
		$this->tickSurvival();
		$this->tickFurnaces();
		$this->tickDrops();
		$this->tickRiding();
		$this->tickLeash();
		$this->tickButtons();
		$now = (int)(microtime(true) * 1000);
		if($this->lastKeepAliveSent === 0){
			$this->lastKeepAliveSent = $now;
			return;
		}
		if($this->keepAlivePending and $now - $this->lastKeepAliveSent >= 30000){
			//两个周期无回显:死链,踢(原版约 15s,这里放宽到 30s)
			$this->disconnect("Timed out");
			return;
		}
		if(!$this->keepAlivePending and $now - $this->lastKeepAliveSent >= 10000){
			$this->lastKeepAliveSent = $now;
			$this->lastKeepAlivePayload = $now;
			$this->keepAlivePending = true;
			$body = new JavaBinaryStream();
			$body->writeLong($now);
			$this->sendPacket(0x20, $body->getBuffer()); //keep_alive
		}
	}

	private function handlePacket(int $id, string $payload){
		switch($this->state){
			case self::STATE_HANDSHAKING:
				$this->handleHandshake($id, $payload);
				break;
			case self::STATE_STATUS:
				$this->handleStatus($id, $payload);
				break;
			case self::STATE_LOGIN:
				$this->handleLogin($id, $payload);
				break;
			case self::STATE_PLAY:
				$this->handlePlay($id, $payload);
				break;
		}
	}

	private function handleHandshake(int $id, string $payload){
		if($id !== 0x00){
			$this->disconnect("Bad handshake");
			return;
		}
		$s = new JavaBinaryStream($payload);
		$this->protocolVersion = $s->readVarInt();
		$address = $s->readString();
		$port = $s->readUShort();
		$nextState = $s->readVarInt();

		if($nextState === 1){
			$this->state = self::STATE_STATUS;
		}elseif($nextState === 2){
			$this->state = self::STATE_LOGIN;
		}else{
			$this->disconnect("Unsupported next state");
		}
	}

	private function handleStatus(int $id, string $payload){
		if($id === 0x00){ //Status Request
			$server = Server::getInstance();
			$info = $server->getQueryInformation();
			$status = [
				"version" => [
					"name" => "1.19.2",
					"protocol" => self::PROTOCOL_VERSION,
				],
				"players" => [
					"max" => $info->getMaxPlayerCount(),
					"online" => $info->getPlayerCount() + $this->interface->getPlaySessionCount(), //PE + Java
					"sample" => [],
				],
				"description" => ["text" => $server->getMotd()],
			];
			$encoded = json_encode($status, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			$body = new JavaBinaryStream();
			$body->writeString($encoded === false ? "{}" : $encoded);
			$this->sendPacket(0x00, $body->getBuffer());
		}elseif($id === 0x01){ //Ping -> Pong
			$s = new JavaBinaryStream($payload);
			$time = $s->readLong();
			$body = new JavaBinaryStream();
			$body->writeLong($time);
			$this->sendPacket(0x01, $body->getBuffer());
			$this->close(); //pong 后客户端将断开
		}
	}

	private function handleLogin(int $id, string $payload){
		if($id !== 0x00){ //Login Start
			$this->disconnect("Unexpected packet during login");
			return;
		}
		if($this->protocolVersion !== self::PROTOCOL_VERSION){
			$this->disconnect("Unsupported protocol version {$this->protocolVersion}, this server only accepts 1.19.2 (protocol " . self::PROTOCOL_VERSION . ")");
			return;
		}

		$s = new JavaBinaryStream($payload);
		$this->username = $s->readString();
		if(!preg_match('/^[A-Za-z0-9_]{3,16}$/', $this->username)){
			$this->disconnect("Invalid username");
			return;
		}
		//同名并发登录:两会话各持一份背包互相覆盖/复制,踢掉旧会话
		$this->interface->kickDuplicateUsername($this);
		//1.19.2 Login Start 尾随:
		//  Optional signature data = timestamp(i64) + publicKey(byte[]) + signature(byte[])
		//  Optional player UUID(16 字节)
		//正版客户端一定带签名密钥,离线客户端不带;必须按 bool 标记精确跳过,
		//否则后续读取错位,而且拿不到客户端真实 UUID(客户端会因 UUID 不一致断开)
		$clientUuid = null;
		try{
			if($s->hasRemaining() and $s->readBool()){
				$s->readLong();                      //timestamp
				$s->get($s->readVarInt());           //publicKey
				$s->get($s->readVarInt());           //signature
			}
			if($s->hasRemaining() and $s->readBool()){
				$clientUuid = $s->readUUID();        //32 hex
			}
		}catch(\Throwable $e){
			Server::getInstance()->getLogger()->warning("[Java] login_start tail parse failed for {$this->username}: " . $e->getMessage());
		}
		Server::getInstance()->getLogger()->info("[Java] login_start user={$this->username} payload=" . strlen($payload) . "B clientUuid=" . ($clientUuid ?? "(none)"));

		//Set Compression(0x03):本包必须按未压缩格式发送,之后的包才启用压缩
		$threshold = 256;
		$sc = new JavaBinaryStream();
		$sc->writeVarInt($threshold);
		$this->sendPacket(0x03, $sc->getBuffer());
		$this->compressionThreshold = $threshold;
		$this->decoder->setThreshold($threshold);

		//Login Success(0x02):offline UUID + username + 空 properties
		//注意:strictErrorHandling 字段 1.19.3(761) 才引入,1.19.2(760) 客户端不认,多写 1 字节会导致
		//"Packet 2/2 (zr) was larger than I expected, found 1 bytes extra whilst reading packet 2" 直接断开
		$this->offlineUuid = $clientUuid !== null ? $clientUuid : md5("OfflinePlayer:" . strtolower($this->username));
		$ls = new JavaBinaryStream();
		$ls->writeUUID($this->offlineUuid);
		$ls->writeString($this->username);
		$ls->writeVarInt(0); //properties: 空数组
		$this->sendPacket(0x02, $ls->getBuffer());

		//Same-name duplicate session would overwrite player data:
		//kick the old one (its close() saves before we load).
		foreach($this->interface->getSessions() as $other){
			if($other !== $this and $other->getUsername() !== null and strtolower($other->getUsername()) === strtolower($this->username)){
				$other->disconnect("Logged in from another location");
			}
		}
		$this->state = self::STATE_PLAY;
		Server::getInstance()->getLogger()->info("[Java] {$this->username} ({$this->ip}:{$this->port}) logged in (session #{$this->sessionId})");
		$this->interface->onPlayReady($this);
	}

	/**
	 * 跳过 chat_command/chat_message 的签名尾部(signedPreview 之后):
	 * previousMessages = varint count + 每项 (sender UUID + signature buffer),
	 * lastRejectedMessage = option (sender UUID + signature buffer);
	 * buffer 均为 varint 长度 + 字节(protocol.json previousMessages 定义)。
	 */
	private function skipSignedChatTail(JavaBinaryStream $s){
		$msgCount = $s->readVarInt();
		if($msgCount < 0 or $msgCount > 20){
			throw new \RuntimeException("bad previousMessages count $msgCount");
		}
		for($i = 0; $i < $msgCount; ++$i){
			$s->readUUID(); //messageSender
			$sigLen = $s->readVarInt();
			if($sigLen < 0 or $sigLen > 4096){
				throw new \RuntimeException("bad signature length $sigLen");
			}
			$s->get($sigLen); //messageSignature
		}
		if($s->readBool()){ //lastRejectedMessage present
			$s->readUUID(); //sender
			$sigLen = $s->readVarInt();
			if($sigLen < 0 or $sigLen > 4096){
				throw new \RuntimeException("bad signature length $sigLen");
			}
			$s->get($sigLen); //signature
		}
	}

	/**
	 * play 阶段入站包(阶段4:接 Player/世界交互)
	 */
	private function handlePlay(int $id, string $payload){
		if($id === 0x04 or $id === 0x05){
			$now = microtime(true);
			$this->chatTokens = min(5.0, $this->chatTokens + ($now - $this->chatTokenTime) * 2.0);
			$this->chatTokenTime = $now;
			if($this->chatTokens < 1.0){
				return; //聊天/命令限速:防单批广播+dispatch 放大
			}
			$this->chatTokens -= 1.0;
		}
		if($this->dead and !in_array($id, [0x00, 0x07, 0x12, 0x03, 0x04, 0x05], true)){
			return; //死亡状态门控:旧代码仅 use_item/attack 查 dead,死亡屏后可远程搬空箱子
		}
		switch($id){
			case 0x00: //teleport_confirm
				break;
			case 0x07: //client_command(perform_respawn / request_stats)
				try{
					$s = new JavaBinaryStream($payload);
					$action = $s->readVarInt();
					if($action === 0 and $this->dead){
						$this->respawn();
					}
				}catch(\Throwable $e){
				}
				break;
			case 0x32: //use_item(吃食物)
				try{
					$s = new JavaBinaryStream($payload);
					$hand = $s->readVarInt();
					$s->readVarInt(); //sequence
					$this->handleUseItem($hand);
				}catch(\Throwable $e){
				}
				break;
			case 0x04: //chat_command(斜杠命令)
				try{
					$s = new JavaBinaryStream($payload);
					$command = $s->readString();
					//1.19.2 额外字段(签名/时间戳):离线模式客户端发空值,必须读完避免 stream 错位
					$s->readLong(); //timestamp
					$s->readLong(); //salt
					//argumentSignatures: varint count + 每项 (argumentName string
					//+ signature buffer[varint 长度]);无 bool 前缀(protocol.json)
					$sigCount = $s->readVarInt();
					if($sigCount < 0 or $sigCount > 64){
						throw new \RuntimeException("bad argumentSignatures count $sigCount");
					}
					for($i = 0; $i < $sigCount; ++$i){
						$s->readString(); //argumentName
						$sigLen = $s->readVarInt();
						if($sigLen < 0 or $sigLen > 4096){
							throw new \RuntimeException("bad signature length $sigLen");
						}
						$s->get($sigLen); //signature bytes
					}
					$s->readBool(); //signedPreview
					$this->skipSignedChatTail($s);
					if($command !== ""){
						if(strpos($command, "genisysform ") === 0){
							$this->handleFormClick($command);
						}else{
							Server::getInstance()->dispatchCommand($this->getCommandSender(), $command);
						}
					}
				}catch(\Throwable $e){
					Server::getInstance()->getLogger()->debug("[Java] command error: " . $e->getMessage());
				}
				break;
			case 0x10: //use_entity(攻击/交互)
				try{
					$s = new JavaBinaryStream($payload);
					$targetEid = $s->readVarInt();
					$mouse = $s->readVarInt();
					if($mouse === 1){ //attack
						$this->handleAttackEntity($targetEid);
					}elseif($mouse === 0 or $mouse === 2){ //interact / interact_at
						$this->interactPeEntity($targetEid);
					}
				}catch(\Throwable $e){
				}
				break;
			case 0x0b: //window_click
				try{
					$s = new JavaBinaryStream($payload);
					$windowId = $s->readUByte();
					$stateId = $s->readVarInt();
					$slot = $s->readShort();
					$mouseButton = $s->readByte();
					$mode = $s->readVarInt();
					$this->handleWindowClick($windowId, $stateId, $slot, $mouseButton, $mode, $s);
				}catch(\Throwable $e){
					Server::getInstance()->getLogger()->info("[Java] window_click error: " . $e->getMessage() . " @ " . $e->getFile() . ":" . $e->getLine());
				}
				break;
			case 0x0c: //close_window
				try{
					$s = new JavaBinaryStream($payload);
					$windowId = $s->readUByte();
					if($windowId === $this->windowId){
						$this->closeWindow();
					}
				}catch(\Throwable $e){
				}
				break;
			case 0x12: //keep_alive 回显:校验 payload 匹配才解除 pending
				try{
					$s = new JavaBinaryStream($payload);
					if((int)$s->readLong() === $this->lastKeepAlivePayload){
						$this->keepAlivePending = false;
					}
				}catch(\Throwable $e){
				}
				break;
			case 0x03: //message_acknowledgement(客户端确认已收到聊天消息)
				try{
					//1.19.2: previousMessages[messageSignature[]]
					//离线模式无需处理签名,消费掉即可
				}catch(\Throwable $e){
				}
				break;
			case 0x08: //settings(Client Information)
				try{
					$s = new JavaBinaryStream($payload);
					$locale = $s->readString();
					$viewDistance = $s->readByte();
					Server::getInstance()->getLogger()->debug("[Java] {$this->username} settings locale=$locale view=$viewDistance");
				}catch(\Throwable $e){
				}
				break;
			case 0x14: //position
			case 0x15: //position_look
				try{
					$s = new JavaBinaryStream($payload);
					$x = $s->readDouble();
					$y = $s->readDouble();
					$z = $s->readDouble();
					if($id === 0x15){
						$yaw = $s->readFloat();
						$pitch = $s->readFloat();
						if(is_finite($yaw) and is_finite($pitch)){
							$this->yaw = $yaw;
							$this->pitch = max(-90.0, min(90.0, $pitch));
						}
					}
					$onGround = $s->readBool();
					if($this->handlePosition($x, $y, $z, $onGround)){
						$this->broadcastPeMove();
					}
				}catch(\Throwable $e){
				}
				break;
			case 0x16: //look
				try{
					$s = new JavaBinaryStream($payload);
					$yaw = $s->readFloat();
					$pitch = $s->readFloat();
					$s->readBool(); //onGround
					if(is_finite($yaw) and is_finite($pitch)){
						$this->yaw = $yaw;
						$this->pitch = max(-90.0, min(90.0, $pitch));
						$this->broadcastPeMove();
					}
				}catch(\Throwable $e){
				}
				break;
			case 0x17: //flying(onGround 状态更新)
				try{
					$s = new JavaBinaryStream($payload);
					$onGround = $s->readBool();
					$this->onGround = $onGround;
				}catch(\Throwable $e){
				}
				break;
			case 0x05: //chat_message
				try{
					$s = new JavaBinaryStream($payload);
					$message = $s->readString();
					//1.19.2 额外字段(签名/时间戳):离线模式客户端发空值,必须读完避免 stream 错位
					$s->readLong(); //timestamp
					$s->readLong(); //salt
					$sigLen = $s->readVarInt(); //signature length
					$s->get($sigLen); //signature bytes
					$s->readBool(); //signedPreview
					$this->skipSignedChatTail($s);
					if(trim($message) !== "" and mb_strlen($message, "UTF-8") <= 255){
						if(!$this->handleFormChatAnswer($message)){
							Server::getInstance()->broadcastMessage("<" . $this->username . "> " . $message);
						}
					}
				}catch(\Throwable $e){
				}
				break;
			case 0x1d: //block_dig(挖掘)
				try{
					$s = new JavaBinaryStream($payload);
					$status = $s->readVarInt();
					list($x, $y, $z) = $s->readPosition();
					$face = $s->readByte();
					$sequence = $s->readVarInt();
					if($status === 5){ //release use item:放下盾/放箭/弩装填/掷三叉戟
						$this->handleReleaseUseItem();
						$this->sendDigAck($x, $y, $z, 0, $sequence, true);
					}elseif($status === 6){ //swap item in hand(F 键主副手互换)
						$main = 36 + $this->heldSlot;
						$tmp = $this->inventory[$main] ?? null;
						$this->inventory[$main] = $this->inventory[45] ?? null;
						$this->inventory[45] = $tmp;
						$this->stopBlocking();
						$this->sendInventory();
						$this->broadcastEquipment();
						$this->sendDigAck($x, $y, $z, 0, $sequence, true);
					}elseif($status === 2){ //Finished Digging:服务端按硬度验时,防瞬挖 Nuker
						if($this->gamemode !== 1){
							$level = $this->level();
							$bid = $level !== null ? $level->getBlockIdAt($x, $y, $z) : 0;
							$hardness = 0.0;
							try{
								$hardness = (float)\pocketmine\block\Block::get($bid)->getHardness();
							}catch(\Throwable $e){
							}
							//原版徒手约 hardness*1.5~5 秒,工具更快;取宽松下限 hardness*0.3
							$need = min(2.0, $hardness * 0.3);
							$started = $this->digStarted["$x,$y,$z"] ?? null;
							if($need > 0.05 and ($started === null or microtime(true) - $started < $need)){
								$this->sendDigAck($x, $y, $z, $bid, $sequence, false);
								break;
							}
						}
						unset($this->digStarted["$x,$y,$z"]);
						$this->handleDig($x, $y, $z, $face, $sequence);
					}else{
						if($status === 0){
							$this->digStarted["$x,$y,$z"] = microtime(true);
							if(count($this->digStarted) > 64){
								$this->digStarted = array_slice($this->digStarted, -32, null, true);
							}
						}elseif($status === 1){
							unset($this->digStarted["$x,$y,$z"]);
						}
						$this->sendDigAck($x, $y, $z, 0, $sequence, false);
					}
				}catch(\Throwable $e){
					Server::getInstance()->getLogger()->debug("[Java] dig error: " . $e->getMessage());
				}
				break;
			case 0x31: //block_place(放置)
				try{
					$s = new JavaBinaryStream($payload);
							$hand = $s->readVarInt();
							list($x, $y, $z) = $s->readPosition();

					$direction = $s->readVarInt();
						$cursorX = $s->readFloat();
						$cursorY = $s->readFloat();
						$cursorZ = $s->readFloat();
						$inside = $s->readBool();
							$sequence = $s->readVarInt();
							if($hand !== 0){
								$this->sendDigAck($x, $y, $z, 0, $sequence, false);
								break; //副手尚未接入库存模型
							}
							//右键容器/工作台/熔炉

						$level = $this->level();
						if($level === null or !$this->canInteractAt($x, $y, $z)){
							$this->sendDigAck($x, $y, $z, 0, $sequence, false);
							break;
						}
						$targetId = $level->getBlockIdAt($x, $y, $z);
						if($targetId === 58 and $level->getBlockDataAt($x, $y, $z) === 1){
							//锻造台(58:1 载体):不打开工作台界面,走 Smithing 升级交互
							$this->handleSmithingTable();
							$this->sendDigAck($x, $y, $z, $targetId, $sequence, true);
							break;
						}
						//载体功能方块:木桶开箱,切石机/织布机/制图台/讲台/信标开功能菜单,其余提示
						$carrier = \pocketmine\block\BlockCarrier::byCarrier($targetId, $level->getBlockDataAt($x, $y, $z));
						if($carrier !== null and in_array($carrier[0], ["barrel", "composter", "smoker", "blast_furnace", "grindstone", "loom", "lectern", "bell", "lodestone", "respawn_anchor", "jukebox", "cartography_table", "fletching_table", "stonecutter", "beehive", "bee_nest", "beacon"], true)){
							if($carrier[0] === "barrel"){
								$opened = $this->openChest($x, $y, $z);
								$this->sendDigAck($x, $y, $z, $targetId, $sequence, $opened);
							}else{
								$this->sendSystemChat("§e" . $carrier[1] . ":Java 端交互未接(PE 端可用)");
								$this->sendDigAck($x, $y, $z, $targetId, $sequence, true);
							}
							break;
						}
						if($targetId === 58){
							$this->openCraftingTable($x, $y, $z);
							$this->sendDigAck($x, $y, $z, $targetId, $sequence, true);
							break;
						}
							if($targetId === 54 or $targetId === 146){
								$opened = $this->openChest($x, $y, $z);
								$this->sendDigAck($x, $y, $z, $targetId, $sequence, $opened);
								break;
							}

						if($targetId === 61 or $targetId === 62){
							$opened = $this->openFurnace($x, $y, $z);
							$this->sendDigAck($x, $y, $z, $targetId, $sequence, $opened);
							break;
						}
						if($targetId === 154 or $targetId === 23 or $targetId === 125){
							//漏斗/发射器/投掷器:通用容器窗口
							$opened = $this->openGenericTile($x, $y, $z);
							$this->sendDigAck($x, $y, $z, $targetId, $sequence, $opened);
							break;
						}
					//末影箱(0.14 无此功能)拦截防误放
						if($targetId === 130){
							$this->sendDigAck($x, $y, $z, $targetId, $sequence, false);
							break;
						}

					//床:设出生点+睡觉跳过夜晚
						if($targetId === 26){
							$this->interactSleep($x, $y, $z);
							$this->sendDigAck($x, $y, $z, $targetId, $sequence, true);
							break;
						}

					//铁砧/附魔台/酿造台/切石机
						if($targetId === 145){
							$this->openAnvil($x, $y, $z);
							$this->sendDigAck($x, $y, $z, $targetId, $sequence, true);
							break;
						}
						if($targetId === 116){
							$this->openEnchanting($x, $y, $z);
							$this->sendDigAck($x, $y, $z, $targetId, $sequence, true);
							break;
						}
							if($targetId === 117){
								$opened = $this->openBrewingStand($x, $y, $z);
								$this->sendDigAck($x, $y, $z, $targetId, $sequence, $opened);
								break;
							}

						if($targetId === 245){
							$this->sendDigAck($x, $y, $z, $targetId, $sequence, false);
							break; //切石机(0.14 无功能)
						}

					//门/活板门/栅栏门/拉杆/按钮:PE 侧翻 meta + 音效
					if($targetId === 64 or $targetId === 71 or ($targetId >= 193 and $targetId <= 197)
						or $targetId === 96 or $targetId === 167 or $targetId === 107
						or ($targetId >= 183 and $targetId <= 187) or $targetId === 69 or $targetId === 77 or $targetId === 143){
							$this->interactPeBlock($x, $y, $z, $targetId);
							$this->sendDigAck($x, $y, $z, $targetId, $sequence, true);
							break;

					}
						$this->handlePlace($x, $y, $z, $direction, $sequence, $cursorX, $cursorY, $cursorZ, $hand);
				}catch(\Throwable $e){
					Server::getInstance()->getLogger()->debug("[Java] place error: " . $e->getMessage());
				}
				break;
			case 0x1f: //steer_vehicle(float sideways, float forward, byte flags: bit0 jump bit1 unmount)
				try{
					$s = new JavaBinaryStream($payload);
					$sideways = $s->readFloat();
					$forward = $s->readFloat();
					$flags = $s->readByte();
					if(is_finite($sideways) and is_finite($forward)){
						$this->vehicleInput = [max(-1.0, min(1.0, $sideways)), max(-1.0, min(1.0, $forward))];
					}
					$this->vehicleJump = ($flags & 0x01) !== 0;
					if(($flags & 0x02) !== 0 and $this->ridingEid !== null){
						$this->dismountPeEntity();
					}
				}catch(\Throwable $e){
				}
				break;
			case 0xa: //enchant_item(附魔台选项点击)
				try{
					$s = new JavaBinaryStream($payload);
					$winId = $s->readByte();
					$option = $s->readByte();
					if($winId === $this->windowId and $this->windowId === 5){
						$this->handleEnchantClick($option);
					}
				}catch(\Throwable $e){
				}
				break;
			case 0x23: //name_item(铁砧改名输入)
				try{
					$s = new JavaBinaryStream($payload);
					$name = mb_substr($s->readString(), 0, 50);
					if($this->windowId === 6 and $this->requireWindowValid()){
						$this->anvilName = $name;
					}
				}catch(\Throwable $e){
				}
				break;
			case 0x28: //held_item_slot 切换手持
				try{
					$s = new JavaBinaryStream($payload);
					$slot = $s->readShort();
					if($slot >= 0 and $slot <= 8 and $slot !== $this->heldSlot){
						$this->heldSlot = $slot;
						$this->stopBlocking();
						$this->broadcastEquipment();
					}
				}catch(\Throwable $e){
				}
				break;
			case 0x0d: //custom_payload(Plugin Message)
				try{
					$s = new JavaBinaryStream($payload);
					$channel = $s->readString();
					$data = $s->getRemaining();
					$this->handleCustomPayload($channel, $data);
				}catch(\Throwable $e){
					Server::getInstance()->getLogger()->debug("[Java] custom_payload error: " . $e->getMessage());
				}
				break;
			case 0x2f: //arm_animation(挥臂/使用副手)
				try{
					$s = new JavaBinaryStream($payload);
					$hand = $s->readVarInt();
					//hand: 0 = main hand, 1 = off hand
					$this->broadcastArmSwing();
				}catch(\Throwable $e){
				}
				break;

			case 0x18: //vehicle_move(骑乘实体位置同步:客户端权威上报,服务端钳速后采纳)
				try{
					$s = new JavaBinaryStream($payload);
					$x = $s->readDouble();
					$y = $s->readDouble();
					$z = $s->readDouble();
					$yaw = $s->readFloat();
					$s->readFloat(); //pitch
					$this->handleVehicleMove($x, $y, $z, $yaw);
				}catch(\Throwable $e){
				}
				break;

			case 0x1e: //entity_action(潜行/疾跑/骑马跳/开背包)
				try{
					$s = new JavaBinaryStream($payload);
					$eid = $s->readVarInt();
					$actionId = $s->readVarInt();
					$jumpBoost = $s->readVarInt();
					if($eid === $this->entityId){
						switch($actionId){
							case 0: //start_sneaking
								if(!$this->sneaking){
									$this->sneaking = true;
									$this->sprinting = false; //原版潜行与疾跑互斥
									$this->broadcastPePose();
								}
								break;
							case 1: //stop_sneaking
								if($this->sneaking){
									$this->sneaking = false;
									$this->broadcastPePose();
								}
								break;
							case 2: //stop_sleeping:只清状态(此前误调 interactSleep 会重复跳夜)
								$this->sleeping = false;
								break;
							case 3: //start_sprinting
								if(!$this->sprinting and !$this->sneaking){
									$this->sprinting = true;
									$this->broadcastPePose();
								}
								break;
							case 4: //stop_sprinting
								if($this->sprinting){
									$this->sprinting = false;
									$this->broadcastPePose();
								}
								break;
							case 5: //start_riding_jump(jumpBoost 0-100 蓄力)
								if($this->ridingEid !== null){
									$this->rideJumpVel = 0.35 + 0.45 * (max(0, min(100, $jumpBoost)) / 100.0);
								}
								break;
							case 6: //stop_riding_jump
								break;
							case 7: //open_inventory:骑乘时开驴/骡箱子(或马背包降级为箱子)
								if($this->ridingEid !== null){
									$level = $this->level();
									$mount = $level !== null ? $level->getEntity($this->ridingEid) : null;
									if($mount !== null and !$mount->closed
										and ($mount instanceof \pocketmine\entity\Donkey or $mount instanceof \pocketmine\entity\Mule)){
										$this->openEntityStorage($mount);
									}
								}
								break;
							case 8: //start_fall_flying(鞘翅滑翔)
							if(!$this->onGround and $this->wearingElytra()){
								$this->gliding = true;
								$this->airborneSince = null;
							}
							break;
								break;
						}
					}
				}catch(\Throwable $e){
				}
				break;

			case 0x0e: //edit_book(书与笔编辑)
				try{
					$s = new JavaBinaryStream($payload);
					for($i = 0; $i < 2; ++$i){
						if($s->readBool()){
							$s->readString(); //pages
							$s->readBool(); //title
						}
					}
					$s->readBool(); //signing
					//TODO: 处理书与笔内容更新
				}catch(\Throwable $e){
				}
				break;

			case 0x19: //steer_boat(bool leftPaddle, bool rightPaddle)
				try{
					$s = new JavaBinaryStream($payload);
					$left = $s->readBool();
					$right = $s->readBool();
					//双桨前进,单桨转向(与 steer_vehicle 输入统一到 vehicleInput)
					$this->vehicleInput = [($left xor $right) ? ($left ? 0.6 : -0.6) : 0.0, ($left or $right) ? 1.0 : 0.0];
				}catch(\Throwable $e){
				}
				break;

			case 0x1b: //craft_recipe_request(合成请求)
				try{
					$s = new JavaBinaryStream($payload);
					$windowId = $s->readByte();
					$recipe = $s->readString();
					$makeAll = $s->readBool();
					//TODO: 执行合成
					Server::getInstance()->getLogger()->debug("[Java] craft recipe=$recipe makeAll=" . ($makeAll ? "yes" : "no"));
				}catch(\Throwable $e){
				}
				break;

			case 0x22: //displayed_recipe(配方书点击)
				try{
					$s = new JavaBinaryStream($payload);
					$recipe = $s->readString();
					//TODO: 处理配方书点击
				}catch(\Throwable $e){
				}
				break;

			case 0x1c: //abilities(飞行/创造模式状态)
				try{
					$s = new JavaBinaryStream($payload);
					$flags = $s->readByte();
					$flying = ($flags & 0x02) !== 0;
					//gamemode/allowFlight 是服务端权威状态,绝不采信客户端上报:
					//旧代码读 creative/allowFlight 位直接赋值,生存玩家发一个
					//abilities 包即可自封创造+飞行且持久化到存档
					$this->flying = $flying and ($this->allowFlight or $this->gamemode === 1);
				}catch(\Throwable $e){
				}
				break;

			case 0x09: //tab_complete(命令补全)
				try{
					$s = new JavaBinaryStream($payload);
					$cmd = $s->readString();
					//TODO: 实现命令补全,返回匹配的命令列表
					Server::getInstance()->getLogger()->debug("[Java] tab_complete: $cmd");
				}catch(\Throwable $e){
				}
				break;

			case 0x2e: //update_sign(告示牌编辑)
				try{
					$s = new JavaBinaryStream($payload);
					$pos = $s->readPosition();
					$lines = [];
					for($i = 0; $i < 4; ++$i){
						$lines[] = $s->readString();
					}
					//TODO: 将告示牌内容写入方块 NBT
					Server::getInstance()->getLogger()->debug("[Java] sign at " . implode(",", $pos) . ": " . implode("|", $lines));
				}catch(\Throwable $e){
				}
				break;

			case 0x26: //select_trade(村民/流浪商人交易选择)
				try{
					$s = new JavaBinaryStream($payload);
					$slot = $s->readVarInt();
					$this->selectTrade($slot);
				}catch(\Throwable $e){
				}
				break;

			case 0x27: //set_beacon_effect(信标效果设置)
				try{
					$s = new JavaBinaryStream($payload);
					$primary = $s->readVarInt();
					$secondary = $s->readVarInt();
					//信标效果:消耗付款槽矿物,给自己上效果(简化)
					$pay = $this->tempSlots[17][0] ?? null;
					$payName = $pay !== null ? JavaBlockMap::itemIdToName((int)$pay[0]) : null;
					if($this->windowId === 17 and $pay !== null and in_array($payName, ["iron_ingot", "gold_ingot", "diamond", "emerald", "netherite_ingot"], true)){
						--$pay[1]; //只消耗 1 个矿物,不吞整组
						$this->tempSlots[17][0] = $pay[1] > 0 ? $pay : null;
						$map = [1 => 1, 3 => 3, 5 => 5, 8 => 8, 10 => 10, 11 => 11];
						if(isset($map[$primary])){
							$this->sendPeEffect($this->entityId, $map[$primary], 0, 200);
						}
						$this->sendSystemChat("信标效果已设置");
						$this->sendWindowItems();
					}
				}catch(\Throwable $e){
				}
				break;

			case 0x21: //recipe_book(配方书)
				try{
					$s = new JavaBinaryStream($payload);
					$action = $s->readVarInt();
					//TODO: 处理配方书交互
					Server::getInstance()->getLogger()->debug("[Java] recipe_book action=$action");
				}catch(\Throwable $e){
				}
				break;

			case 0x1a: //pick_item(热栏快捷键 swap)
				try{
					$s = new JavaBinaryStream($payload);
					$slot = $s->readVarInt();
					if($slot >= 0 and $slot <= 8){
						//TODO: 与当前手持交换
						Server::getInstance()->getLogger()->debug("[Java] pick_item slot=$slot");
					}
				}catch(\Throwable $e){
				}
				break;

			case 0x2b: //set_creative_slot(创造模式物品栏)
				try{
					$s = new JavaBinaryStream($payload);
					$slot = $s->readShort();
					$item = self::readSlot($s);
					if($slot >= 0){
						//TODO: 写入创造模式物品栏
						Server::getInstance()->getLogger()->debug("[Java] creative slot=$slot item=" . json_encode($item));
					}
				}catch(\Throwable $e){
				}
				break;

			default:
				Server::getInstance()->getLogger()->debug("[Java] play packet 0x" . strtoupper(dechex($id)) . " len " . strlen($payload) . " from #{$this->sessionId}");
				break;
		}
	}

	/**
	 * Java 玩家数据文件路径:服务端数据目录 players/java/ 下按用户名存 JSON。
	 * 文件名做安全处理防路径穿越(与鉴权无关):只保留 [a-z0-9_.-],
	 * 并附用户名哈希后缀避免清洗后撞名(如 "a/b" 与 "a_b")。
	 */
	private function playerDataPath() : ?string{
		if($this->username === null or $this->username === ""){
			return null;
		}
		$lower = strtolower($this->username);
		$safe = preg_replace('/[^a-z0-9_.-]/', '_', $lower);
		$safe = trim((string)$safe, '.');
		if($safe === "" or $safe === "." or $safe === ".."){
			$safe = "player";
		}
		$safe = substr($safe, 0, 48);
		return Server::getInstance()->getDataPath() . "players" . DIRECTORY_SEPARATOR . "java" . DIRECTORY_SEPARATOR
			. $safe . "-" . substr(sha1($lower), 0, 8) . ".json";
	}

	/** 校验存档槽位 [itemId,count,tag?],非法返回 null */
	private static function sanitizeSavedSlot($slot) : ?array{
		if(!is_array($slot) or !isset($slot[0]) or !isset($slot[1])){
			return null;
		}
		$id = (int)$slot[0];
		$count = (int)$slot[1];
		if($id <= 0 or $count <= 0){
			return null;
		}
		$count = min(64, $count);
		$tag = (isset($slot[2]) and is_array($slot[2])) ? $slot[2] : null;
		return $tag !== null ? [$id, $count, $tag] : [$id, $count];
	}

	/**
	 * 加载 Java 玩家数据(startGame 时调用一次):背包/盔甲/副手/手持/经验/
	 * 血量/饥饿/位置/朝向/游戏模式。文件损坏只记日志并改名留档,不崩服。
	 */
	private function loadPlayerData(){
		if($this->playerDataLoaded){
			return;
		}
		$this->playerDataLoaded = true;
		$path = $this->playerDataPath();
		if($path === null or !is_file($path)){
			return;
		}
		try{
			$raw = @file_get_contents($path);
			$data = $raw !== false ? json_decode($raw, true) : null;
			if(!is_array($data)){
				Server::getInstance()->getLogger()->warning("[Java] player data corrupt for {$this->username}, starting fresh: $path");
				@rename($path, $path . ".bad." . time());
				return;
			}
			if(isset($data["inventory"]) and is_array($data["inventory"])){
				foreach($data["inventory"] as $slot => $item){
					$slot = (int)$slot;
					if($slot < 0 or $slot > 45){
						continue;
					}
					$clean = self::sanitizeSavedSlot($item);
					if($clean !== null){
						$this->inventory[$slot] = $clean;
					}
				}
			}
			if(isset($data["heldSlot"])){
				$this->heldSlot = max(0, min(8, (int)$data["heldSlot"]));
			}
			if(isset($data["exp"])){
				$this->exp = max(0, (int)$data["exp"]);
			}
			if(isset($data["health"]) and is_numeric($data["health"])){
				$this->javaHealth = max(1.0, min(20.0, (float)$data["health"]));
			}
			if(isset($data["food"])){
				$this->food = max(0, min(20, (int)$data["food"]));
			}
			if(isset($data["saturation"]) and is_numeric($data["saturation"])){
				$this->saturation = max(0.0, min(20.0, (float)$data["saturation"]));
			}
			if(isset($data["gamemode"])){
				$gm = (int) $data["gamemode"];
				$this->gamemode = ($gm >= 0 and $gm <= 2) ? $gm : 0; //adventure (2) round-trips too
			}
			if(isset($data["yaw"]) and is_numeric($data["yaw"]) and is_finite((float)$data["yaw"])){
				$this->yaw = (float)$data["yaw"];
			}
			if(isset($data["pitch"]) and is_numeric($data["pitch"]) and is_finite((float)$data["pitch"])){
				$this->pitch = max(-90.0, min(90.0, (float)$data["pitch"]));
			}
			if(isset($data["spawnPoint"]) and is_array($data["spawnPoint"]) and count($data["spawnPoint"]) === 3){
				$sx = (float)$data["spawnPoint"][0]; $sy = (float)$data["spawnPoint"][1]; $sz = (float)$data["spawnPoint"][2];
				if(is_finite($sx) and is_finite($sy) and is_finite($sz) and $sy >= 0.0 and $sy <= 512.0){
					$this->customSpawn = [$sx, $sy, $sz];
				}
			}
			//出生点维度 + 所在维度(旧存档无此字段=主世界)
			if(isset($data["spawnLevel"]) and is_string($data["spawnLevel"]) and $data["spawnLevel"] !== ""){
				$this->customSpawnLevel = $data["spawnLevel"];
			}
			if(isset($data["level"]) and is_string($data["level"]) and $data["level"] !== ""){
				$this->savedLevelName = $data["level"];
			}
			if(isset($data["position"]) and is_array($data["position"]) and count($data["position"]) === 3){
				$px = (float)$data["position"][0];
				$py = (float)$data["position"][1];
				$pz = (float)$data["position"][2];
				if(is_finite($px) and is_finite($py) and is_finite($pz)
					and abs($px) <= 30000000.0 and abs($pz) <= 30000000.0 and $py >= -64.0 and $py <= 512.0){
					$this->savedPosition = [$px, $py, $pz];
				}
			}
		}catch(\Throwable $e){
			Server::getInstance()->getLogger()->warning("[Java] player data load failed for {$this->username}: " . $e->getMessage());
		}
	}

	/**
	 * 保存 Java 玩家数据(close/断线/周期性调用):临时文件 + rename 原子写。
	 * 死亡状态按出生点满血保存,避免下次登录卡在死亡屏幕。
	 */
	/** Persist inventory + write back any open container window. Used by
	 * autosave/backup/save-all so Java state is not up to 5 minutes
	 * staler than the world (dupe/loss on restore). Closes the window:
	 * container write-back is snapshot-merge on close by design. */
	public function flushForSave(){
		if($this->windowId !== 0){
			$this->closeWindow();
		}
		$this->savePlayerData();
	}

	private function savePlayerData(){
		if(!$this->spawned or $this->state !== self::STATE_PLAY){
			return;
		}
		$path = $this->playerDataPath();
		if($path === null){
			return;
		}
		try{
			$inventory = [];
			foreach($this->inventory as $slot => $item){
				$slot = (int)$slot;
				if($slot < 0 or $slot > 45 or $item === null){
					continue;
				}
				$clean = self::sanitizeSavedSlot($item);
				if($clean !== null){
					$inventory[$slot] = $clean;
				}
			}
			//死亡状态按出生点满血保存:位置与 level 必须同维度,
			//否则重连把主世界出生点坐标套到末地 level 上
			$saveLevel = $this->getLevel();
			$savePosition = $this->position;
			if($this->dead){
				$savePosition = $this->customSpawn ?? $this->spawnPoint;
				$spawnLevel = ($this->customSpawn !== null and $this->customSpawnLevel !== null)
					? Server::getInstance()->getLevelByName($this->customSpawnLevel) : null;
				$saveLevel = $spawnLevel ?? Server::getInstance()->getDefaultLevel();
			}
			$data = [
				"version" => 1,
				"username" => $this->username,
				"inventory" => $inventory,
				"heldSlot" => $this->heldSlot,
				"exp" => $this->exp,
				"health" => $this->dead ? 20.0 : $this->javaHealth,
				"food" => $this->dead ? 20 : $this->food,
				"saturation" => $this->dead ? 5.0 : $this->saturation,
				"gamemode" => $this->gamemode,
				"position" => $savePosition,
				"level" => $saveLevel !== null ? $saveLevel->getFolderName() : null,
				"yaw" => $this->yaw,
				"pitch" => $this->pitch,
				"spawnPoint" => $this->customSpawn,
				"spawnLevel" => $this->customSpawnLevel,
				"savedAt" => time(),
			];
			$json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			if($json === false){
				return;
			}
			$dir = dirname($path);
			if(!is_dir($dir)){
				@mkdir($dir, 0777, true);
			}
			//统一走原子写:旧实现 Windows 先 unlink 再 rename,中间崩溃
			//玩家数据直接消失;writeAtomically 有回滚。
			if(!\pocketmine\scheduler\FileWriteTask::writeAtomically($path, $json)){
				Server::getInstance()->getLogger()->warning("[Java] player data save failed for {$this->username}: atomic write failed");
			}
		}catch(\Throwable $e){
			Server::getInstance()->getLogger()->warning("[Java] player data save failed for {$this->username}: " . $e->getMessage());
		}
	}

	/**
	 * login 成功后由 onPlayReady 调用:发送 spawn 序列
	 */
	public function startGame(){
		if($this->spawned or $this->closed){
			return;
		}
		$server = Server::getInstance();
		$defaultLevel = $server->getDefaultLevel();
		if($defaultLevel === null){
			$this->disconnect("No default level");
			return;
		}
		$this->loadPlayerData(); //背包/经验/血量/存档位置等
		//恢复存档所在维度:此前 Java 玩家在末地下线重连必回主世界,
		//坐标却按末地存档套用。level 字段不存在/已卸载时回主世界。
		$level = $defaultLevel;
		if($this->savedLevelName !== null){
			$savedLevel = $server->getLevelByName($this->savedLevelName);
			if($savedLevel !== null){
				$level = $savedLevel;
			}
		}
		$this->currentLevel = ($level === $defaultLevel) ? null : $level;
		if($level->getDimension() === \pocketmine\level\Level::DIMENSION_END and $this->savedPosition === null){
			$spawn = new \pocketmine\level\Position(
				\pocketmine\level\generator\End::SPAWN_X + 0.5,
				(float)\pocketmine\level\generator\End::SPAWN_Y,
				\pocketmine\level\generator\End::SPAWN_Z + 0.5, $level);
		}else{
			$spawn = $level->getSpawnLocation();
		}
		//出生中心区块必须在发 Join Game 前准备好:只同步加载/生成 1 个中心块(约 0.5-2s),
		//否则玩家初始处于空气中,客户端重力会在首区块抵达前把人送进虚空。
		$spawnCx = ((int)floor($spawn->x)) >> 4;
		$spawnCz = ((int)floor($spawn->z)) >> 4;
		try{
			if($level->getChunk($spawnCx, $spawnCz) === null){
				$level->loadChunk($spawnCx, $spawnCz, true);
			}
		}catch(\Throwable $e){
			Server::getInstance()->getLogger()->warning("[Java] spawn chunk load failed: " . $e->getMessage());
		}
		$spawnChunk = $level->getChunk($spawnCx, $spawnCz);
		if($spawnChunk === null or !$this->chunkHasTerrain($spawnChunk)){
			$this->disconnect("Spawn chunk is unavailable");
			return;
		}
		//只在出生中心已加载地形内找安全落点;其余区块仍由 tickWorld 限流补齐。
		//缺失区块由 worldReady 后的 tickWorld 逐个限流生成;避免登录阶段阻塞/虚空循环。
		$found = false;
		for($dx = 0; $dx < 16 and !$found; ++$dx){
			for($dz = 0; $dz < 16 and !$found; ++$dz){
				$wx = ($spawnCx << 4) + $dx;
				$wz = ($spawnCz << 4) + $dz;
				$hy = $spawnChunk->getHighestBlockAt($dx, $dz, false);
				if($hy === false or $hy === null or $hy < 1){
					continue;
				}
				$bid = $level->getBlockIdAt($wx, $hy, $wz);
				if($bid !== 0 and $bid !== 8 and $bid !== 9){
					$spawn = $spawn->setComponents($wx + 0.5, $hy + 1.1, $wz + 0.5);
					$found = true;
				}
			}
		}


		if(!$found){
			//出生区块全是水面/无陆地时退而求其次落在最高方块上方,
			//旧代码直接踢人:新世界海洋出生点 Java 玩家永远进不来
			for($dx = 0; $dx < 16 and !$found; ++$dx){
				for($dz = 0; $dz < 16 and !$found; ++$dz){
					$hy = $spawnChunk->getHighestBlockAt($dx, $dz, false);
					if($hy !== false and $hy !== null and $hy >= 1){
						$spawn = $spawn->setComponents(($spawnCx << 4) + $dx + 0.5, $hy + 1.1, ($spawnCz << 4) + $dz + 0.5);
						$found = true;
					}
				}
			}
		}
		if(!$found){
			$this->disconnect("No safe spawn position in spawn chunk");
			return;
		}
		//spawnPoint 是重生回退点:无个人出生点时为主世界出生点,
		//不能用当前维度(末地/下界)的落点冒充
		$defaultSpawn = $defaultLevel->getSpawnLocation();
		$this->spawnPoint = $this->customSpawn ?? [$defaultSpawn->x, $defaultSpawn->y, $defaultSpawn->z];
		$this->position = [$spawn->x, $spawn->y, $spawn->z];
		//存档位置:所在区块有地形才采用,否则回退世界出生点(防卡虚空/未生成区)
		if($this->savedPosition !== null){
			$saveCx = ((int)floor($this->savedPosition[0])) >> 4;
			$saveCz = ((int)floor($this->savedPosition[2])) >> 4;
			try{
				if($level->getChunk($saveCx, $saveCz) === null){
					$level->loadChunk($saveCx, $saveCz, true);
				}
				$saveChunk = $level->getChunk($saveCx, $saveCz);
				if($saveChunk !== null and $this->chunkHasTerrain($saveChunk)){
					$this->position = $this->savedPosition;
				}
			}catch(\Throwable $e){
			}
			$this->savedPosition = null;
		}
		$this->lastPositionTime = microtime(true);
		$this->spawned = true;

		//Join Game (0x25 = 37)
		//注意:1.19.2 protocol 760 客户端包 ID: login(join_game)=37(0x25), map=38(0x26)。
		//之前误写成 0x26,客户端把 join_game 当成 map 包解析,报 "Packet 0/38 ... found 15460 bytes extra"
		$p = new JavaBinaryStream();
		$p->writeInt($this->entityId);
		$p->writeBool(false); //hardcore
		$p->writeUByte($this->gamemode); //gamemode(存档恢复)
		$p->writeByte(-1); //previous gamemode
		$p->writeVarInt(3); //world names
		$p->writeString("minecraft:overworld");
		$p->writeString("minecraft:the_end");
		$p->writeString("minecraft:the_nether");
		$p->put(JavaCodec::build()); //registry codec(网络 NBT)
		$p->writeString($this->dimensionName()); //dimension type
		$p->writeString($this->dimensionName()); //dimension name
		$p->writeLong(0); //hashed seed
		$p->writeVarInt(20); //max players
		$p->writeVarInt(self::CLIENT_VIEW_DISTANCE); //view distance
		$p->writeVarInt(self::CLIENT_VIEW_DISTANCE); //simulation distance
		$p->writeBool(false); //reduced debug info
		$p->writeBool(true); //enable respawn screen
		$p->writeBool(false); //is debug world
		$p->writeBool(false); //is flat
		$p->writeBool(false); //no death location
		$this->sendPacket(0x25, $p->getBuffer());

		//Difficulty (0x0b)
		$p = new JavaBinaryStream();
		$p->writeByte(1); //easy
		$p->writeBool(true); //locked
		$this->sendPacket(0x0b, $p->getBuffer());

		//Player Info (0x36) add_player: 自己
		$p = new JavaBinaryStream();
		$p->writeVarInt(0); //action: add_player
		$p->writeVarInt(1); //count
		$p->writeUUID($this->offlineUuid);
		$p->writeString($this->username);
		$p->writeVarInt(0); //properties
		$p->writeVarInt($this->gamemode); //gamemode
		$p->writeVarInt(0); //ping
		$p->writeBool(false); //no display name
		$p->writeBool(false); //no crypto/sig data(客户端接受,离线与正版一致)
		$this->sendPacket(0x37, $p->getBuffer()); //player_info

		//Spawn Position (0x4e)
		$p = new JavaBinaryStream();
		$p->writePosition((int)$spawn->x, (int)$spawn->y, (int)$spawn->z);
		$p->writeFloat(0.0);
		$this->sendPacket(0x4d, $p->getBuffer()); //spawn_position

		//Player Abilities (0x31):创造模式带 allowFlying+creative 标志
		$p = new JavaBinaryStream();
		$p->writeByte($this->gamemode === 1 ? 0x0c : 0);
		$p->writeFloat(0.05);
		$p->writeFloat(0.1);
		$this->sendPacket(0x31, $p->getBuffer());

		//Held Item Slot (0x4a): byte
		$p = new JavaBinaryStream();
		$p->writeByte($this->heldSlot);
		$this->sendPacket(0x4a, $p->getBuffer());

		//Update Time (0x5c): gameTime long + dayTime long
		$p = new JavaBinaryStream();
		$p->writeLong(0);
		$p->writeLong(6000);
		$this->sendPacket(0x5c, $p->getBuffer());

		//Tags (0x6b):1.19.2 原版客户端在进服后必须有此包,否则部分界面/物品解析异常
		$p = new JavaBinaryStream();
		$p->writeVarInt(0); //空 tag 列表
		$this->sendPacket(0x6b, $p->getBuffer());

		//Declare Commands (0x6a):1.19.2 里此包 ID 是 0x0f(declare_commands),不是 0x6a。
		//nodeCount varint + 每个 command_node + rootIndex varint。空节点表会导致
		//客户端 Brigadier IndexOutOfBounds 直接断开,所以发一个只有 root 的最小合法树。
		$p = new JavaBinaryStream();
		$p->writeVarInt(1); //node count
		$p->writeByte(0x00); //node flags: 0 = root(无类型、无子节点位)
		$p->writeVarInt(0); //children count
		$p->writeVarInt(0); //rootIndex
		$this->sendPacket(0x0f, $p->getBuffer()); //declare_commands

		//Declare Recipes (0x6a):空配方表(合法,客户端配方书为空)
		$p = new JavaBinaryStream();
		$p->writeVarInt(0); //recipes count
		$this->sendPacket(0x6a, $p->getBuffer()); //declare_recipes

		//Server Data (0x42):motd/icon/聊天预览/安全聊天
		$p = new JavaBinaryStream();
		$p->writeBool(true); //has motd
		$p->writeString(json_encode(["text" => Server::getInstance()->getMotd()], JSON_UNESCAPED_UNICODE));
		$p->writeBool(false); //no icon
		$p->writeBool(false); //previews chat
		$p->writeBool(false); //enforces secure chat
		$this->sendPacket(0x42, $p->getBuffer());

		//Should Display Chat Preview (0x4e):显式关闭聊天预览,避免客户端显示"Chat is out of date"警告
		$p = new JavaBinaryStream();
		$p->writeBool(false);
		$this->sendPacket(0x4e, $p->getBuffer());

		//Initialize World Border (0x1f):默认边界(不设会沿用 0 直径,部分版本会卡加载)
		$p = new JavaBinaryStream();
		$p->writeDouble(0.0); //x
		$p->writeDouble(0.0); //z
		$p->writeDouble(29999984.0); //old diameter
		$p->writeDouble(29999984.0); //new diameter
		$p->writeVarLong(0); //speed
		$p->writeVarInt(29999984); //portal teleport boundary
		$p->writeVarInt(5); //warning blocks
		$p->writeVarInt(15); //warning time
		$this->sendPacket(0x1f, $p->getBuffer());

		//Update View Distance (0x4c):原版客户端靠它决定"加载地形"需要多少区块,
		//不发送的话客户端沿用默认视距(10),永远等不齐区块而卡在加载界面
		$p = new JavaBinaryStream();
		$p->writeVarInt(self::CLIENT_VIEW_DISTANCE);
		$this->sendPacket(0x4c, $p->getBuffer()); //update_view_distance

		//Update View Position (0x4b)
		$cx = ((int)floor($this->position[0])) >> 4;
		$cz = ((int)floor($this->position[2])) >> 4;
		$p = new JavaBinaryStream();
		$p->writeVarInt($cx);
		$p->writeVarInt($cz);
		$this->sendPacket(0x4b, $p->getBuffer()); //update_view_position

		//初始天气同步
		$level2 = $this->level();
		if($level2 !== null and $level2->isRaining()){
			$this->sendWeather(true);
		}

		//spawn 周围区块:中心区块已在 Join Game 前保证为真实地形;其它格只发已加载区块。
		//未加载区块先不发空包,交由 tickWorld 限流生成后发送,避免客户端先按虚空开始重力下落。
		$sent = 0;
		for($dx = -self::SPAWN_CHUNK_RADIUS; $dx <= self::SPAWN_CHUNK_RADIUS; ++$dx){
			for($dz = -self::SPAWN_CHUNK_RADIUS; $dz <= self::SPAWN_CHUNK_RADIUS; ++$dz){
				$chunkX = $cx + $dx;
				$chunkZ = $cz + $dz;
				$chunk = $level->getChunk($chunkX, $chunkZ);
					if($chunk !== null and $this->chunkHasTerrain($chunk)){
						$this->sendChunk($chunkX, $chunkZ, $chunk, $dx === 0 and $dz === 0);
						++$sent;
					}

			}
		}
		Server::getInstance()->getLogger()->info("[Java] Sent spawn sequence to {$this->username} ($sent chunks)");
		$this->worldReady = true;

		//Player Position And Look (0x39)
		$p = new JavaBinaryStream();
		$p->writeDouble($this->position[0]);
		$p->writeDouble($this->position[1]);
		$p->writeDouble($this->position[2]);
		$p->writeFloat($this->yaw);
		$p->writeFloat($this->pitch);
		$p->writeByte(0); //flags: 全绝对坐标
		$p->writeVarInt(1); //teleport id
		$p->writeBool(false); //dismount vehicle
		$this->sendPacket(0x39, $p->getBuffer()); //position

		//Update Health (0x55):放在 Position 之后,mineflayer 触发 spawn 时坐标已正确
		$this->sendHealth();
		if($this->exp > 0){
			$this->addExp(0); //同步存档经验条
		}

		//PE 侧可见性上线(玩家列表+实体+加入广播)
		$this->spawnToPe();

		//把已在服的 PE 玩家同步给 Java 客户端(列表全服,实体只同维度)
		foreach(Server::getInstance()->getOnlinePlayers() as $pePlayer){
			$this->sendNamedEntity($pePlayer, true, $pePlayer->getLevel() === $this->getLevel());
		}

		//同步物品栏(存档恢复或全空),mineflayer 依赖首次 window_items 建立 inventory
		$this->sendInventory();

		//开发/测试用启动包:GENISYS_JAVA_STARTER=1 时给原木与工作台
		if(getenv("GENISYS_JAVA_STARTER") === "1" and $this->inventory === []){
			foreach([["oak_log", 16], ["crafting_table", 1], ["torch", 8], ["furnace", 1], ["raw_iron", 4], ["coal", 4], ["apple", 4]] as $entry){
				$id = JavaBlockMap::blockItemId($entry[0]);
				if($id !== null){
					$this->addToInventory([$id, $entry[1]]);
				}
			}
			$this->sendInventory();
		}
	}

	/**
	 * 发送单个区块并登记
	 */
	/**
	 * 取已生成区块:优先缓存,否则同步磁盘读(loadChunk generate=false 不触发异步生成,无死锁)
	 */
	private function loadedChunk(Level $level, int $cx, int $cz){
		$chunk = $level->getChunk($cx, $cz);
		if($chunk === null){
			//gen=true:缺区块就同步生成,否则客户端视距内的区块永远没有地形
			$level->loadChunk($cx, $cz, true);
			$chunk = $level->getChunk($cx, $cz);
		}
		return $chunk;
	}

	/**
	 * 区块是否有实际地形(全空气=未生成)
	 */
	private function chunkHasTerrain(\pocketmine\level\format\FullChunk $chunk) : bool{
		$b = $chunk->getBlockIdArray();
		//preg 扫描遇首个非零字节即停,免 substr_count 全量数 32KB(空区块每 tick 都查)
		return is_string($b) and strlen($b) === 32768 and preg_match("/[^\x00]/", $b) === 1;
	}

	private function sendChunk(int $cx, int $cz, \pocketmine\level\format\FullChunk $chunk, bool $sync = false){
		$key = "$cx,$cz";
		$this->sentChunks[$key] = true;
		//注册 ChunkLoader 防止 Level 回收该区块(否则 getBlockIdAt 会读到空)
		$level = $this->getLevel();
		if($level !== null){
			$level->registerChunkLoader($this, $cx, $cz, false);
		}
		$worldId = $level !== null ? (string)$level->getId() : "default";
		if($sync){
			//spawn 中心区块:同步(走缓存)保证 Join/Position 前地形就绪
			$this->sendPacket(0x21, JavaChunkSerializer::serializeCached($chunk, $worldId, $cx, $cz));
			return;
		}
		//异步序列化+跨会话缓存:主线程只提取快照,重活在 worker;命中时回调同步发生
		$seq = ($this->chunkRequestSeq[$key] ?? 0) + 1;
		$this->chunkRequestSeq[$key] = $seq;
		$snapshot = JavaChunkSerializer::extractSnapshot($chunk, $cx, $cz);
		JavaChunkCache::requestAsync($worldId, $snapshot, function($bytes) use($cx, $cz, $key, $seq, $worldId){
			if($this->closed or !isset($this->sentChunks[$key]) or ($this->chunkRequestSeq[$key] ?? 0) !== $seq){
				return; //会话已关/区块已卸载/已有更新请求:丢弃旧结果
			}
			if($bytes === null){
				//异步失败同步回退:重新取当前区块(可能已变)走缓存同步序列化
				$level = $this->getLevel();
				$chunk = $level !== null ? $level->getChunk($cx, $cz) : null;
				if($chunk === null){
					return;
				}
				$bytes = JavaChunkSerializer::serializeCached($chunk, $worldId, $cx, $cz);
			}
			$this->sendPacket(0x21, $bytes);
		});
	}

	/**
	 * tick:区块跟随加载/卸载 + PE 玩家位置同步
	 */
	private function tickWorld(){
		if(!$this->worldReady){
			return;
		}
		$level = $this->level();
		if($level === null){
			return;
		}
		if(++$this->timeUpdateTick % 40 === 0){
			$p = new JavaBinaryStream();
			$p->writeLong($level->getTime());
			$p->writeLong($level->getTime());
			$this->sendPacket(0x5c, $p->getBuffer()); //update_time
			//天气轮询(0.14 旧 Weather 系统驱动,变化才发)
			$rain = $level->isRaining();
			if($rain !== $this->lastRainState){
				$this->lastRainState = $rain;
				$this->sendWeather($rain);
			}
		}

		//虚空统一伤害致死(与 PE Entity CAUSE_VOID 一致):此前 Java 端
		//掉虚空被免费拉回出生点,末地掉虚空无惩罚。每 0.5s 4 点,
		//创造/图腾/吸收都不豁免(damage 的 void cause 处理)。
		if($this->position[1] < -8 and !$this->dead
			and (microtime(true) - $this->lastVoidPull) >= 0.5){
			$this->lastVoidPull = microtime(true);
			$this->damage(4.0, "掉进了虚空", "void");
		}

		$cx = ((int)floor($this->position[0])) >> 4;
		$cz = ((int)floor($this->position[2])) >> 4;

		//加载视野半径内的已生成区块:优先发已生成区块;缺区块时每 3 tick 生成 1 个
		//(shim 下同步生成一次 0.5-2s,连发会让主线程卡数秒 → PE 客户端 RakNet 超时断线!)
		//中心区块未变且半径内已全部发送真实区块时跳过整轮扫描+卸载巡检(静止玩家每 tick
		//白扫 25 格+explode 全部已发键);占位/缺块/预算未发完时 chunkScanComplete=false 继续扫,
		//sentChunks 被外部清空(切维度)时条数不足同样触发重扫。占位被真实地形替换走 onChunkChanged。
		++$this->genTick;
		$radius = self::CLIENT_VIEW_DISTANCE;
		$viewChunks = (2 * $radius + 1) * (2 * $radius + 1);
		if($this->chunkScanCenter !== [$cx, $cz] or !$this->chunkScanComplete
			or count($this->sentChunks) < $viewChunks){
		$budget = 4;
		$canGenerate = ($this->genTick % 3 === 0);
		for($dx = -$radius; $dx <= $radius and $budget > 0; ++$dx){
			for($dz = -$radius; $dz <= $radius and $budget > 0; ++$dz){
				$key = ($cx + $dx) . "," . ($cz + $dz);
				$emptySent = isset($this->sentChunks[$key]) and $this->sentChunks[$key] === 1;
				if(isset($this->sentChunks[$key]) and !$emptySent){
					continue; //真实区块已发送
				}
				$chunk = $level->getChunk($cx + $dx, $cz + $dz);
				if($chunk === null){
					if(!$canGenerate){
						continue; //本轮不生成,先发其它已生成的
					}
					$level->loadChunk($cx + $dx, $cz + $dz, true);
					$chunk = $level->getChunk($cx + $dx, $cz + $dz);
				}
				if($chunk === null or !$this->chunkHasTerrain($chunk)){
					//空包只作为临时占位(state=1),区块有真实地形后必须再发一次替换;不能标成永久已发
					if(!$emptySent){
						$this->sentChunks[$key] = 1;
						$this->sendPacket(0x21, JavaChunkSerializer::serializeEmpty($cx + $dx, $cz + $dz));
						--$budget;
					}
					continue;
				}
				$this->sendChunk($cx + $dx, $cz + $dz, $chunk);
				--$budget;
			}
		}

		//卸载半径 4 外的(只可能在中心移动后出现,故与扫描同门控)
		foreach(array_keys($this->sentChunks) as $key){
			list($kx, $kz) = explode(",", $key);
			if(abs((int)$kx - $cx) > 3 or abs((int)$kz - $cz) > 3){
				unset($this->sentChunks[$key]);
				if($level !== null){
					$level->unregisterChunkLoader($this, (int)$kx, (int)$kz);
				}
				$body = new JavaBinaryStream();
				$body->writeInt((int)$kx);
				$body->writeInt((int)$kz);
				$this->sendPacket(0x1c, $body->getBuffer()); //unload_chunk
			}
		}
		$this->chunkScanCenter = [$cx, $cz];
		$realSent = 0;
		for($dx = -$radius; $dx <= $radius; ++$dx){
			for($dz = -$radius; $dz <= $radius; ++$dz){
				if(($this->sentChunks[($cx + $dx) . "," . ($cz + $dz)] ?? null) === true){
					++$realSent;
				}
			}
		}
		$this->chunkScanComplete = $realSent >= $viewChunks;
		}

		//PE 实体同步(动物/怪物/掉落物/箭等,Java 眼里世界才"活")
		$this->tickPeEntities($level, $cx, $cz);

		//PE 玩家手持/盔甲同步(每 20 tick 检查一次变化)
		$this->tickPeEquipment();

		//PE 玩家位置同步(位移>0.25 才发);跨维度 PE 玩家销毁实体不发位置,
		//切回同维度时补发实体(列表在 join 时已全服同步)
		foreach(Server::getInstance()->getOnlinePlayers() as $pePlayer){
			$hid = spl_object_id($pePlayer);
			if($pePlayer->getLevel() !== $level){
				if(isset($this->pePlayers[$hid])){
					$this->despawnNamedEntityOnly($pePlayer);
				}
				continue;
			}
			$cur = [$pePlayer->x, $pePlayer->y, $pePlayer->z, $pePlayer->yaw, $pePlayer->pitch];
			if(!isset($this->pePlayers[$hid])){
				$this->sendNamedEntity($pePlayer, false, true);
				continue;
			}
		$last = $this->pePlayers[$hid];
		if(abs($cur[0] - $last[0]) < 0.25 and abs($cur[1] - $last[1]) < 0.25 and abs($cur[2] - $last[2]) < 0.25
			and abs($cur[3] - $last[3]) < 1.0 and abs($cur[4] - $last[4]) < 1.0){
			continue;
		}
		//必须保留 $last[5](PE 实体 id):直接覆盖会把它丢掉,
		//下个 tick $last[5] 为 null → writeVarInt(null) 致命错误,JavaInterface 整个被卸载
		$eid = $last[5];
		$this->pePlayers[$hid] = [$cur[0], $cur[1], $cur[2], $cur[3], $cur[4], $eid];
		$dx = ($cur[0] - $last[0]) * 4096;
		$dy = ($cur[1] - $last[1]) * 4096;
		$dz = ($cur[2] - $last[2]) * 4096;
		if(abs($dx) > 4096 * 6 or abs($dy) > 4096 * 6 or abs($dz) > 4096 * 6){
			$body2 = new JavaBinaryStream();
			$body2->writeVarInt($eid);
			$body2->writeDouble($cur[0]);
			$body2->writeDouble($cur[1]);
			$body2->writeDouble($cur[2]);
			$body2->writeUByte((int)round($cur[3] * 256 / 360) & 0xff);
			$body2->writeUByte((int)round($cur[4] * 256 / 360) & 0xff);
			$body2->writeBool(false);
			$this->sendPacket(0x66, $body2->getBuffer()); //entity_teleport
		}else{
			$body = new JavaBinaryStream();
			$body->writeVarInt($eid);
			$body->writeShort((int)round($dx));
			$body->writeShort((int)round($dy));
			$body->writeShort((int)round($dz));
			$body->writeUByte((int)round($cur[3] * 256 / 360) & 0xff);
			$body->writeUByte((int)round($cur[4] * 256 / 360) & 0xff);
			$body->writeBool(false);
			$this->sendPacket(0x29, $body->getBuffer()); //entity_position_and_rotation
		}
		}
	}

	/**
	 * 按钮自动回弹(1 秒后还原 meta + Java 端状态同步走 onBlockChanged)
	 */
	private function tickButtons(){
		if($this->pendingButtons === []){
			return;
		}
		$now = microtime(true);
		$level = $this->level();
		foreach($this->pendingButtons as $i => $btn){
			if($now < $btn[5]){
				continue;
			}
			unset($this->pendingButtons[$i]);
			if($level !== null){
				try{
					$level->setBlock(new \pocketmine\math\Vector3($btn[0], $btn[1], $btn[2]), \pocketmine\block\Block::get($btn[3], $btn[4]), false, true);
					//PE 红石失活
					$peBlock = $level->getBlock(new \pocketmine\math\Vector3($btn[0], $btn[1], $btn[2]));
					if($peBlock instanceof \pocketmine\block\StoneButton){
						$peBlock->deactivate();
					}
				}catch(\Throwable $e){
				}
			}
		}
	}

	/**
	 * PE 实体巡检:视野内新实体 spawn、位移同步、离开视野销毁。
	 * Java eid 直接用 PE 实体 id(与玩家 id 同一 Level 计数器,天然唯一)。
	 */
	private function tickPeEntities($level, int $cx, int $cz){
		//死亡实体:先播倒地(health=0),0.8s 后销毁
		if($this->peDeathTimes !== []){
			$now = microtime(true);
			foreach($this->peDeathTimes as $eid => $t){
				if($now - $t >= 0.8){
					$b = new JavaBinaryStream();
					$b->writeVarInt(1); //count
					$b->writeVarInt($eid);
					$this->sendPacket(0x3b, $b->getBuffer()); //entity_destroy
					unset($this->peDeathTimes[$eid]);
				}elseif($now - $t < 0.1){
					//刚死:health=0 触发客户端倒地动画
					$this->sendEntityHealth($eid, 0.0);
				}
			}
		}
		$px = $this->position[0];
		$py = $this->position[1];
		$pz = $this->position[2];
		$seen = [];
		foreach($level->getEntities() as $entity){
			if($entity instanceof \pocketmine\Player or $entity->closed){
				continue;
			}
			if(abs($entity->x - $px) > 40 or abs($entity->z - $pz) > 40 or $entity->y < -4 or $entity->y > 140){
				continue;
			}
			//实体必须在其区块已发送给客户端时才同步
			$ecx = ((int)floor($entity->x)) >> 4;
			$ecz = ((int)floor($entity->z)) >> 4;
			if(!isset($this->sentChunks[$ecx . "," . $ecz])){
				continue;
			}
			$key = spl_object_id($entity);
			$seen[$key] = true;
			if(!isset($this->peEntities[$key])){
				$this->sendPeEntitySpawn($entity);
				continue;
			}
			//PE 掉落物拾取:走近 1.5 格内自动进 Java 背包,PE 侧移除
			if($entity instanceof \pocketmine\entity\Item and !$entity->closed){
				$ddx = $entity->x - $px;
				$ddy = $entity->y - $py;
				$ddz = $entity->z - $pz;
				if($ddx * $ddx + $ddy * $ddy + $ddz * $ddz < 2.25){
					$slot = self::javaItemOf($entity->getItem());
					if($slot !== null){
						$this->addToInventory($slot);
						//collect 动画(collected → collector → count)
						$c = new JavaBinaryStream();
						$c->writeVarInt($entity->getId());
						$c->writeVarInt($this->getEntityId());
						$c->writeVarInt(1);
						$this->sendPacket(0x65, $c->getBuffer()); //collect
						$entity->close(); //PE 侧消失,下 tick destroy 同步
					}
				}
				continue; //掉落物不做移动同步
			}
				$info = $this->peEntities[$key];
				//位移/转向/速度变化时同步,避免静止旋转和物理速度丢失
				$dx = ($entity->x - $info[1]) * 4096;
				$dy = ($entity->y - $info[2]) * 4096;
				$dz = ($entity->z - $info[3]) * 4096;
				//静止实体角度逐 tick 不变:相等时免 fmod(angleDiff 内部)
				$dYaw = $entity->yaw === $info[4] ? 0.0 : $this->angleDiff($entity->yaw, $info[4]);
				$dPitch = $entity->pitch === $info[5] ? 0.0 : $this->angleDiff($entity->pitch, $info[5]);
				$moveChanged = abs($dx) >= 820 or abs($dy) >= 820 or abs($dz) >= 820;
				$rotationChanged = abs($dYaw) >= 4 or abs($dPitch) >= 4;
				$velocityChanged = !isset($info[8]) or abs($entity->motionX - $info[8]) > 0.001
					or abs($entity->motionY - ($info[9] ?? 0)) > 0.001 or abs($entity->motionZ - ($info[10] ?? 0)) > 0.001;
				if(!$moveChanged and !$rotationChanged and !$velocityChanged){
					continue;
				}
				$eid = $info[6];
				$this->peEntities[$key] = [$info[0], $entity->x, $entity->y, $entity->z, $entity->yaw, $entity->pitch, $eid, $info[7] ?? null, $entity->motionX, $entity->motionY, $entity->motionZ];

				if($moveChanged){
					if(abs($dx) > 4096 * 6 or abs($dy) > 4096 * 6 or abs($dz) > 4096 * 6){
						$b = new JavaBinaryStream();
						$b->writeVarInt($eid);
						$b->writeDouble($entity->x);
						$b->writeDouble($entity->y);
						$b->writeDouble($entity->z);
						$b->writeUByte((int)round($entity->yaw * 256 / 360) & 0xff);
						$b->writeUByte((int)round($entity->pitch * 256 / 360) & 0xff);
						$b->writeBool(false);
						$this->sendPacket(0x66, $b->getBuffer()); //entity_teleport
					}else{
						$b = new JavaBinaryStream();
						$b->writeVarInt($eid);
						$b->writeShort((int)round($dx));
						$b->writeShort((int)round($dy));
						$b->writeShort((int)round($dz));
						$b->writeUByte((int)round($entity->yaw * 256 / 360) & 0xff);
						$b->writeUByte((int)round($entity->pitch * 256 / 360) & 0xff);
						$b->writeBool(false);
						$this->sendPacket(0x29, $b->getBuffer()); //entity_position_and_rotation
					}
					}elseif($rotationChanged){
						//原地转向不能发相对移动包:单独发 entity_look(0x2a)
						$b = new JavaBinaryStream();
						$b->writeVarInt($eid);
						$b->writeUByte((int)round($entity->yaw * 256 / 360) & 0xff);
						$b->writeUByte((int)round($entity->pitch * 256 / 360) & 0xff);
						$b->writeBool(false);
						$this->sendPacket(0x2a, $b->getBuffer()); //entity_look
				}
				if($rotationChanged){
					$head = new JavaBinaryStream();
					$head->writeVarInt($eid);
					$head->writeUByte((int)round($entity->yaw * 256 / 360) & 0xff);
					$this->sendPacket(0x3f, $head->getBuffer()); //entity_head_rotation
				}

				//速度变化必须单独发 entity_velocity;相对移动/纯旋转包不携带速度
				if($velocityChanged){
					$v = new JavaBinaryStream();
					$v->writeVarInt($eid);
					$v->writeShort(max(-32768, min(32767, (int)round($entity->motionX * 8000))));
					$v->writeShort(max(-32768, min(32767, (int)round($entity->motionY * 8000))));
					$v->writeShort(max(-32768, min(32767, (int)round($entity->motionZ * 8000))));
					$this->sendPacket(0x52, $v->getBuffer()); //entity_velocity
				}
				//血量变化同步(0.14 Entity 基类带 health)

			$hp = $entity->getHealth();
			if(!isset($info[7]) or $info[7] !== $hp){
				if($hp > 0){
					$this->sendEntityHealth($eid, (float)$hp);
				}
				$this->peEntities[$key][7] = $hp;
			}
		}
		//销毁消失/走远的实体
		foreach($this->peEntities as $key => $info){
			if(isset($seen[$key])){
				continue;
			}
			$entity = $info[0];
			if(!$entity->closed and abs($entity->x - $px) <= 44 and abs($entity->z - $pz) <= 44){
				continue; //仍在范围内(本 tick 未遍历到,下 tick 再看)
			}
			if(isset($this->peDeathTimes[$info[6]])){
				continue; //死亡动画中,由 peDeathTimes 流程销毁
			}
			$b = new JavaBinaryStream();
			$b->writeVarInt(1); //count
			$b->writeVarInt($info[6]);
			$this->sendPacket(0x3b, $b->getBuffer()); //entity_destroy
			unset($this->peEntities[$key]);
		}
	}

	/**
	 * 角度差(取 -180..180)
	 */
	private function angleDiff(float $a, float $b) : float{
		$d = fmod($a - $b + 540, 360) - 180;
		return $d;
	}

	/**
	 * PE 实体 spawn → Java(spawn_entity 0x00 + entity_metadata 0x50)
	 */
	private function sendPeEntitySpawn($entity){
		//按实体类映射:借模型的新实体(NETWORK_ID 复用)在 Java 端显示真身
		$javaType = JavaEntityMap::toJavaForEntity($entity);
		if($javaType === null){
			return;
		}
		$eid = $entity->getId();
		$this->peEntities[spl_object_id($entity)] = [$entity, $entity->x, $entity->y, $entity->z, $entity->yaw, $entity->pitch, $eid, $entity->getHealth(), $entity->motionX, $entity->motionY, $entity->motionZ];

		$b = new JavaBinaryStream();
		$b->writeVarInt($eid);
		$b->writeUUID(md5("PEEntity:" . $eid . ":" . spl_object_id($entity)));
		$b->writeVarInt($javaType);
		$b->writeDouble($entity->x);
		$b->writeDouble($entity->y);
		$b->writeDouble($entity->z);
		$b->writeUByte((int)round($entity->pitch * 256 / 360) & 0xff);
		$b->writeUByte((int)round($entity->yaw * 256 / 360) & 0xff);
		$b->writeUByte((int)round($entity->yaw * 256 / 360) & 0xff);
		$b->writeVarInt(0); //object data
		$b->writeShort((int)round($entity->motionX * 8000));
		$b->writeShort((int)round($entity->motionY * 8000));
		$b->writeShort((int)round($entity->motionZ * 8000));
		$this->sendPacket(0x00, $b->getBuffer()); //spawn_entity

		$this->sendPeEntityMetadata($entity, $eid);
	}

	/**
	 * 物品/掉落方块等实体的必需元数据
	 */
	private function sendPeEntityMetadata($entity, int $eid){
		$m = new JavaBinaryStream();
		$has = false;
		$m->writeVarInt($eid);
		if($entity instanceof \pocketmine\entity\Item){
			$item = $entity->getItem();
			$slot = self::javaItemOf($item);
			if($slot !== null){
				$has = true;
				$m->writeVarInt(8); //index 8 = ItemStack
				$m->writeVarInt(6); //type slot
				$this->writeSlot($m, $slot);
			}
			}elseif($entity instanceof \pocketmine\entity\FallingSand){
				$blockId = $entity->getBlock(); //0.14 返回 int 方块 id,不是 Block 对象
				$blockMeta = $entity->getDamage();
				if(is_int($blockId) and $blockId > 0){
					$has = true;
					$m->writeVarInt(8); //index 8 = block state
					$m->writeVarInt(12); //type optional block_id:present bool + varint
					$m->writeBool(true);
					$m->writeVarInt(JavaBlockMap::toJava($blockId, $blockMeta));
				}
			}
		if(!$has){
			return;
		}
		$m->writeByte(0xff); //metadata 结束
		$this->sendPacket(0x50, $m->getBuffer()); //entity_metadata
	}

	/**
	 * PE 玩家手持/盔甲 → Java entity_equipment(0x53);变化才发
	 */
	private function tickPeEquipment(){
		if(++$this->equipmentTick % 20 !== 0){
			return;
		}
		$px = $this->position[0];
		$pz = $this->position[2];
		foreach(Server::getInstance()->getOnlinePlayers() as $pePlayer){
			if($pePlayer->getLevel() !== $this->getLevel()
				or !isset($this->pePlayers[spl_object_id($pePlayer)])){
				continue; //跨维度/还没 spawn 过不发装备
			}
			if(abs($pePlayer->x - $px) > 40 or abs($pePlayer->z - $pz) > 40){
				continue;
			}
			$inv = $pePlayer->getInventory();
			$slots = [
				0 => $inv->getItemInHand(),
				2 => $inv->getArmorItem(0), //boots
				3 => $inv->getArmorItem(1), //leggings
				4 => $inv->getArmorItem(2), //chestplate
				5 => $inv->getArmorItem(3), //helmet
			];
			$hash = "";
			foreach($slots as $slot => $item){
				$hash .= $slot . ":" . ($item === null ? "-" : ($item->getId() . ":" . $item->getDamage() . ":" . $item->getCount())) . ",";
			}
			$hid = spl_object_id($pePlayer);
			if(isset($this->equipCache[$hid]) and $this->equipCache[$hid] === $hash){
				continue;
			}
			$this->equipCache[$hid] = $hash;
			$eid = $this->pePlayers[$hid][5];
			foreach($slots as $slot => $item){
				$slotData = self::javaItemOf($item);
				if($slot === 0 and $slotData === null){
					continue; //空手不发
				}
				$b = new JavaBinaryStream();
				$b->writeVarInt($eid);
				$b->writeVarInt($slot);
				$this->writeSlot($b, $slotData); //null → present=false
				$this->sendPacket(0x53, $b->getBuffer()); //entity_equipment
			}
		}
	}

	/**
	 * PE Item 对象 → Java slot [itemId, count, tag?];附魔/名字 NBT 双向翻译;不可翻译返回 null
	 * @return array|null
	 */
	private static function javaItemOf($item) : ?array{
		if($item === null or $item->getCount() <= 0){
			return null;
		}
		$name = JavaBlockMap::peItemName($item->getId(), $item->getDamage());
		if($name === "golden_apple" and \pocketmine\item\TotemOfUndying::isTotem($item)){
			$name = "totem_of_undying"; //只有 NBT 标记、meta 不是 2 的图腾也认
		}
		if($name === null){
			return null;
		}
		$id = JavaBlockMap::blockItemId($name);
		if($id === null){
			return null;
		}
		//PE NBT(ench/display)→ Java tag
		$tag = null;
		try{
			$nbt = $item->getNamedTag();
			if($nbt !== null and count($nbt) > 0){
				$enchTag = $nbt["ench"] ?? null;
				if($enchTag !== null){
					$enchs = [];
					foreach($enchTag as $e){
						$peId = (int)$e["id"]->getValue();
						$javaId = JavaBlockMap::ENCH_PE_TO_JAVA[$peId] ?? null;
						if($javaId !== null){
							$enchs[] = [$javaId, (int)$e["lvl"]->getValue()];
						}
					}
					if($enchs !== []){
						$tag["ench"] = $enchs;
					}
				}
				$displayTag = $nbt["display"] ?? null;
				if($displayTag !== null){
					$dn = $displayTag["Name"] ?? null;
					if($dn !== null and (string)$dn->getValue() !== ""){
						$tag["name"] = (string)$dn->getValue(); //0.14 命名是纯文本
					}
				}
			}
		}catch(\Throwable $e){
		}
		//潜影盒内容 → tag.shulker([[slot, javaSlot],...]);烟花时长 → tag.flight
		if($item->getId() === \pocketmine\item\Item::SHULKER_BOX){
			$data = $item->getCustomBlockData();
			if($data !== null and isset($data->Items)){
				$contents = [];
				foreach($data->Items as $entry){
					if(!($entry instanceof \pocketmine\nbt\tag\CompoundTag) or !isset($entry->Slot)){
						continue;
					}
					$sub = self::javaItemOf(\pocketmine\item\ShulkerBox::itemFromEntry($entry));
					if($sub !== null){
						$contents[] = [(int)$entry->Slot->getValue(), $sub];
					}
				}
				if($contents !== []){
					$tag["shulker"] = $contents;
				}
			}
		}elseif($item->getId() === \pocketmine\item\Item::FIREWORK_ROCKET){
			$tag["flight"] = max(1, min(3, (int)$item->getDamage()));
		}
		//药水类型(PE meta)→ tag.potion:Java 槽位本身不带药水种类,不存则酿造链断裂
		if($item->getId() === \pocketmine\item\Item::POTION or $item->getId() === \pocketmine\item\Item::SPLASH_POTION){
			$tag["potion"] = (int)$item->getDamage();
		}
		//工具/盔甲耐久损耗(PE meta)→ Java tag.damage(NBT Damage);修补附魔靠它
		if(($item->isTool() or $item->isArmor()) and $item->getDamage() > 0){
			$tag["damage"] = (int)$item->getDamage();
		}
		if($tag === null){
			return [$id, min(64, $item->getCount())];
		}
		return [$id, min(64, $item->getCount()), $tag];
	}

	/**
	 * 方块环境音效(named_sound_effect 0x17,字符串路径不受注册表限制)
	 */
	private function playBlockSound(int $peId, int $x, int $y, int $z, string $action){
		$cat = self::blockSoundCategory($peId);
		if($cat === null){
			return;
		}
		$b = new JavaBinaryStream();
		$b->writeString("minecraft:block." . $cat . "." . $action);
		$b->writeVarInt(0); //category: master
		$b->writeInt($x * 8); //Effect Position = block pos * 8
		$b->writeInt($y * 8);
		$b->writeInt($z * 8);
		$b->writeFloat(0.8);
		$b->writeFloat(1.0);
		$this->sendPacket(0x17, $b->getBuffer()); //named_sound_effect
	}

	/**
	 * PE 方块 id → 声音类别(粗分石头/木/土/沙/玻璃/羊毛);未知 null
	 */
	private static function blockSoundCategory(int $peId) : ?string{
		switch($peId){
			case 2: case 3: case 60: case 110: case 198: case 243: case 59: case 83: case 81: case 31:
				return "grass";
			case 5: case 17: case 47: case 53: case 84: case 126: case 157: case 158: case 133: case 63: case 68:
			case 64: case 193: case 194: case 195: case 196: case 197: case 96: case 167: case 85: case 107:
				return "wood";
			case 12: case 13: case 24: case 179: case 82:
				return "sand";
			case 20: case 102: case 95: case 160:
				return "glass";
			case 35: case 171:
				return "wool";
			case 8: case 9: case 10: case 11: case 0:
				return null;
			default:
				return "stone"; //石头系兜底(矿石/金属/下界岩/砖)
		}
	}

	/**
	 * 把 PE 玩家作为命名实体发给 Java 客户端
	 */
	public function sendNamedEntity(\pocketmine\Player $pePlayer, bool $withList = false, bool $withEntity = true){
		$hid = spl_object_id($pePlayer);
		if($withEntity){
			$this->pePlayers[$hid] = [$pePlayer->x, $pePlayer->y, $pePlayer->z, $pePlayer->yaw, $pePlayer->pitch, $pePlayer->getId()];
		}

		if($withList){
			//player_info add_player
			$p = new JavaBinaryStream();
			$p->writeVarInt(0); //add_player
			$p->writeVarInt(1);
			$p->writeUUID(md5("PEPlayer:" . $pePlayer->getName()));
			$p->writeString($pePlayer->getName());
			$p->writeVarInt(0); //properties
			$p->writeVarInt(0); //gamemode
			$p->writeVarInt(60); //ping
			$p->writeBool(false);
			$p->writeBool(false);
			$this->sendPacket(0x37, $p->getBuffer());
		}

		if(!$withEntity){
			return; //跨维度只补玩家列表,不发实体
		}
		//named_entity_spawn (0x02): eid varint, uuid, x/y/z double, yaw/pitch u8(角度/256)
		$p = new JavaBinaryStream();
		$p->writeVarInt($pePlayer->getId());
		$p->writeUUID(md5("PEPlayer:" . $pePlayer->getName()));
		$p->writeDouble($pePlayer->x);
		$p->writeDouble($pePlayer->y);
		$p->writeDouble($pePlayer->z);
		$p->writeUByte((int)round($pePlayer->yaw * 256 / 360) & 0xff);
		$p->writeUByte((int)round($pePlayer->pitch * 256 / 360) & 0xff);
		$this->sendPacket(0x02, $p->getBuffer());
	}

	/**
	 * PE 玩家下线:从 Java 侧移除
	 */
	public function despawnNamedEntity(\pocketmine\Player $pePlayer){
		unset($this->equipCache[spl_object_id($pePlayer)]);
		$hid = spl_object_id($pePlayer);
		unset($this->pePlayers[$hid]);

		$body = new JavaBinaryStream();
		$body->writeVarInt(1); //count
		$body->writeVarInt($pePlayer->getId());
		$this->sendPacket(0x3b, $body->getBuffer()); //entity_destroy

		//player_info remove
		$p = new JavaBinaryStream();
		$p->writeVarInt(4); //remove_player
		$p->writeVarInt(1);
		$p->writeUUID(md5("PEPlayer:" . $pePlayer->getName()));
		$this->sendPacket(0x37, $p->getBuffer());
	}

	/** 只销毁 PE 玩家实体(切维度),保留玩家列表条目 */
	public function despawnNamedEntityOnly(\pocketmine\Player $pePlayer){
		unset($this->equipCache[spl_object_id($pePlayer)], $this->pePlayers[spl_object_id($pePlayer)]);
		$body = new JavaBinaryStream();
		$body->writeVarInt(1);
		$body->writeVarInt($pePlayer->getId());
		$this->sendPacket(0x3b, $body->getBuffer()); //entity_destroy
	}

	/**
	 * 把另一个 Java 玩家显示给本客户端
	 */
	public function spawnJavaPlayer(JavaSession $other, bool $withList = true, bool $withEntity = true){
		if($this->closed or $this->state !== self::STATE_PLAY or $other === $this){
			return;
		}
		if($withEntity){
			$this->javaPlayerPos[$other->getSessionId()] = [
				$other->position[0], $other->position[1], $other->position[2], $other->yaw, $other->pitch,
				($other->sneaking ? 2 : 0) | ($other->sprinting ? 1 : 0), //姿态键,变化时发 metadata
			];
		}
		if($withList){
			$p = new JavaBinaryStream();
			$p->writeVarInt(0); //add_player
			$p->writeVarInt(1);
			$p->writeUUID($other->getOfflineUuid());
			$p->writeString((string)$other->getUsername());
			$p->writeVarInt(0);
			$p->writeVarInt(0);
			$p->writeVarInt(60);
			$p->writeBool(false);
			$p->writeBool(false);
			$this->sendPacket(0x37, $p->getBuffer());
		}
		if(!$withEntity){
			return; //跨维度只补玩家列表,不发实体
		}
		$p = new JavaBinaryStream();
		$p->writeVarInt($other->getEntityId());
		$p->writeUUID($other->getOfflineUuid());
		$p->writeDouble($other->position[0]);
		$p->writeDouble($other->position[1]);
		$p->writeDouble($other->position[2]);
		$p->writeUByte((int)round($other->yaw * 256 / 360) & 0xff);
		$p->writeUByte((int)round($other->pitch * 256 / 360) & 0xff);
		$this->sendPacket(0x02, $p->getBuffer()); //named_entity_spawn
		if($other->sneaking or $other->sprinting){
			$this->sendJavaPose($other); //补发当前姿态,免得新观察者看到站立模型
		}
		$this->sendEquipmentOf($other);
		$this->sendHandActiveOf($other);
	}

	/**
	 * 移除另一个 Java 玩家
	 */
	public function despawnJavaPlayer(JavaSession $other){
		unset($this->javaPlayerPos[$other->getSessionId()]);
		$p = new JavaBinaryStream();
		$p->writeVarInt(1);
		$p->writeVarInt($other->getEntityId());
		$this->sendPacket(0x3b, $p->getBuffer()); //entity_destroy
		$p = new JavaBinaryStream();
		$p->writeVarInt(4); //remove_player
		$p->writeVarInt(1);
		$p->writeUUID($other->getOfflineUuid());
		$this->sendPacket(0x37, $p->getBuffer());
	}

	/** 只销毁另一个 Java 玩家实体(切维度),保留玩家列表条目 */
	public function despawnJavaEntityOnly(JavaSession $other){
		unset($this->javaPlayerPos[$other->getSessionId()]);
		$p = new JavaBinaryStream();
		$p->writeVarInt(1);
		$p->writeVarInt($other->getEntityId());
		$this->sendPacket(0x3b, $p->getBuffer()); //entity_destroy
	}

	/**
	 * 本玩家切维度/重生后通知观察者:旧维度 despawn 实体、新维度
	 * spawn 实体(双向,含给自己补发新维度玩家),PE 观察者同理。
	 * 此前 switchDimension/respawn 谁都不通知:旧维度留幽灵实体,
	 * 新维度看不见人,自己也看不见新维度已有玩家。
	 */
	private function notifyObserversDimensionChange($oldLevel, $newLevel){
		foreach(Server::getInstance()->getInterfaces() as $interface){
			if(!($interface instanceof JavaInterface)){
				continue;
			}
			foreach($interface->getSessions() as $other){
				if($other === $this){
					continue;
				}
				if($other->getLevel() === $oldLevel){
					$other->despawnJavaEntityOnly($this);
				}
				if($other->getLevel() === $newLevel){
					$other->spawnJavaPlayer($this, false, true);
					$this->spawnJavaPlayer($other, false, true);
				}
			}
		}
		if($this->peEntityId !== 0){
			foreach(Server::getInstance()->getOnlinePlayers() as $pePlayer){
				if($pePlayer->getLevel() === $oldLevel and $oldLevel !== $newLevel){
					$pk = new RemovePlayerPacket();
					$pk->eid = $this->peEntityId;
					$pk->clientId = $this->peUuid();
					$pePlayer->dataPacket($pk);
				}
				if($pePlayer->getLevel() === $newLevel){
					$this->spawnToPePlayer($pePlayer);
				}
			}
		}
	}

	/**
	 * 另一个 Java 玩家移动了:发相对/绝对位移
	 */
	public function onJavaMove(JavaSession $from){
		if($this->closed or $this->state !== self::STATE_PLAY){
			return;
		}
		$sid = $from->getSessionId();
		if(!isset($this->javaPlayerPos[$sid])){
			return;
		}
		$last = $this->javaPlayerPos[$sid];
		$poseKey = ($from->sneaking ? 2 : 0) | ($from->sprinting ? 1 : 0);
		$cur = [$from->position[0], $from->position[1], $from->position[2], $from->yaw, $from->pitch, $poseKey];
		$this->javaPlayerPos[$sid] = $cur;
		if(($last[5] ?? 0) !== $poseKey){
			$this->sendJavaPose($from); //姿态变化:Java 观察者同步潜行/疾跑模型
		}
		$dx = ($cur[0] - $last[0]) * 4096;
		$dy = ($cur[1] - $last[1]) * 4096;
		$dz = ($cur[2] - $last[2]) * 4096;
		if(abs($dx) > 4096 * 6 or abs($dy) > 4096 * 6 or abs($dz) > 4096 * 6){
			$p = new JavaBinaryStream();
			$p->writeVarInt($from->getEntityId());
			$p->writeDouble($cur[0]);
			$p->writeDouble($cur[1]);
			$p->writeDouble($cur[2]);
			$p->writeUByte((int)round($cur[3] * 256 / 360) & 0xff);
			$p->writeUByte((int)round($cur[4] * 256 / 360) & 0xff);
			$p->writeBool(false);
			$this->sendPacket(0x66, $p->getBuffer()); //entity_teleport
		}else{
			$p = new JavaBinaryStream();
			$p->writeVarInt($from->getEntityId());
			$p->writeShort((int)round($dx));
			$p->writeShort((int)round($dy));
			$p->writeShort((int)round($dz));
			$p->writeUByte((int)round($cur[3] * 256 / 360) & 0xff);
			$p->writeUByte((int)round($cur[4] * 256 / 360) & 0xff);
			$p->writeBool(false);
			$this->sendPacket(0x29, $p->getBuffer()); //entity_move_look
		}
	}

	/**
	 * 播放另一个 Java 玩家的挥臂动画
	 */
	public function sendJavaAnimation(JavaSession $from){
		if($this->closed or $this->state !== self::STATE_PLAY){
			return;
		}
		$p = new JavaBinaryStream();
		$p->writeVarInt($from->getEntityId());
		$p->writeVarInt(0); //swing main arm
		$this->sendPacket(0x03, $p->getBuffer()); //animation
	}

	/**
	 * 广播挥臂动画给所有 Java 会话
	 */
	public function broadcastArmSwing(){
		foreach(Server::getInstance()->getInterfaces() as $interface){
			if($interface instanceof JavaInterface){
				$interface->broadcastJavaAnimation($this);
			}
		}
	}

	/** 手持物品某附魔等级(Java tag ench),无则 0 */
	private function heldEnchantLevel(string $javaEnchId) : int{
		$item = $this->inventory[36 + $this->heldSlot] ?? null;
		foreach($item[2]["ench"] ?? [] as $e){
			if($e[0] === $javaEnchId){
				return max(0, (int)$e[1]);
			}
		}
		return 0;
	}

	/** 盔甲四件某附魔等级总和(槽 5-8 头/胸/腿/靴) */
	private function armorEnchantLevel(string $javaEnchId) : int{
		$total = 0;
		for($slot = 5; $slot <= 8; ++$slot){
			$item = $this->inventory[$slot] ?? null;
			foreach($item[2]["ench"] ?? [] as $e){
				if($e[0] === $javaEnchId){
					$total += max(0, (int)$e[1]);
				}
			}
		}
		return $total;
	}


	/** 附魔伤害加成(与战斗公平包接口:伤害计算在此读附魔) */
	private function enchantDamageBonus($target) : float{
		$bonus = 0.0;
		$sharp = $this->heldEnchantLevel("minecraft:sharpness");
		if($sharp > 0){
			$bonus += 0.5 + 0.5 * $sharp;
		}
		if($target instanceof \pocketmine\entity\Entity){
			$smite = $this->heldEnchantLevel("minecraft:smite");
			if($smite > 0 and ($target instanceof \pocketmine\entity\Zombie
				or $target instanceof \pocketmine\entity\Skeleton)){
				$bonus += 2.5 * $smite;
			}
			$bane = $this->heldEnchantLevel("minecraft:bane_of_arthropods");
			if($bane > 0 and ($target instanceof \pocketmine\entity\Spider
				or $target instanceof \pocketmine\entity\CaveSpider
				or $target instanceof \pocketmine\entity\Silverfish)){
				$bonus += 2.5 * $bane;
			}
		}
		return $bonus;
	}

	/** 火焰附加/击退附魔命中效果(PE 实体目标) */
	private function applyHitEnchants(\pocketmine\entity\Entity $target){
		$fire = $this->heldEnchantLevel("minecraft:fire_aspect");
		if($fire > 0){
			try{
				$target->setOnFire($fire * 4);
			}catch(\Throwable $e){
			}
		}
		$kb = $this->heldEnchantLevel("minecraft:knockback");
		if($kb > 0 and $target instanceof \pocketmine\entity\Living){
			try{
				$dx = $target->x - $this->position[0];
				$dz = $target->z - $this->position[2];
				$len = sqrt($dx * $dx + $dz * $dz);
				if($len > 0.001){
					$target->knockBack($target, 0, $dx / $len, $dz / $len, 0.4 + 0.4 * $kb);
				}
			}catch(\Throwable $e){
			}
		}
	}

	/**
	 * 手持武器 [基础伤害, 攻击速度]。
	 * 基础伤害与 PE Player 原生 damageTable 一致(canonical=服务器内容集,
	 * 双端同武器同伤害);攻击速度取 Java 1.19.2 原版值,供冷却缩放用。
	 */
	private function getJavaWeaponProfile() : array{
		$item = $this->inventory[36 + $this->heldSlot] ?? null;
		$name = $item === null ? "" : (JavaBlockMap::itemIdToName($item[0]) ?? "");
		if(strpos($name, "netherite_sword") !== false) return [8.0, 1.6];
		if(strpos($name, "diamond_sword") !== false) return [7.0, 1.6];
		if(strpos($name, "iron_sword") !== false) return [6.0, 1.6];
		if(strpos($name, "stone_sword") !== false) return [5.0, 1.6];
		if(strpos($name, "sword") !== false) return [4.0, 1.6];
		if(strpos($name, "trident") !== false) return [9.0, 1.1];
		if(strpos($name, "netherite_axe") !== false) return [7.0, 1.0];
		if(strpos($name, "diamond_axe") !== false) return [6.0, 1.0];
		if(strpos($name, "iron_axe") !== false) return [5.0, 0.9];
		if(strpos($name, "golden_axe") !== false) return [3.0, 1.0];
		if(strpos($name, "_axe") !== false) return [3.0, 0.8];
		if(strpos($name, "netherite_pickaxe") !== false) return [6.0, 1.2];
		if(strpos($name, "diamond_pickaxe") !== false) return [5.0, 1.2];
		if(strpos($name, "iron_pickaxe") !== false) return [4.0, 1.2];
		if(strpos($name, "stone_pickaxe") !== false) return [3.0, 1.2];
		if(strpos($name, "_pickaxe") !== false) return [2.0, 1.2];
		if(strpos($name, "netherite_shovel") !== false) return [5.0, 1.0];
		if(strpos($name, "diamond_shovel") !== false) return [4.0, 1.0];
		if(strpos($name, "iron_shovel") !== false) return [3.0, 1.0];
		if(strpos($name, "stone_shovel") !== false) return [2.0, 1.0];
		if(strpos($name, "_shovel") !== false) return [1.0, 1.0];
		if(strpos($name, "netherite_hoe") !== false) return [1.0, 4.0];
		if(strpos($name, "diamond_hoe") !== false) return [1.0, 4.0];
		if(strpos($name, "iron_hoe") !== false) return [1.0, 3.0];
		if(strpos($name, "stone_hoe") !== false) return [1.0, 2.0];
		if(strpos($name, "_hoe") !== false) return [1.0, 1.0];
		return [1.0, 4.0]; //空手/其他物品
	}

	/**
	 * 计算一次成功攻击的最终伤害并重置冷却计时(唯一伤害管线)。
	 * 冷却缩放 1.9+ 原版公式 strength=clamp(间隔*攻速,0,1),系数 0.2+0.8*strength^2;
	 * 暴击:下落中+非疾跑+strength>0.848 时基础伤害 x1.5。
	 * 附魔加成(锋利/亡灵杀手/节肢杀手)由 enchantDamageBonus 只算一次,不受冷却缩放。
	 * 只应在攻击已通过距离/目标校验、确定命中时调用。
	 * @param mixed $target PE Entity|JavaSession|null
	 */
	private function computeJavaAttackDamage($target = null) : float{
		$profile = $this->getJavaWeaponProfile();
		$now = microtime(true);
		$strength = $this->lastAttackTime <= 0.0 ? 1.0
			: max(0.0, min(1.0, ($now - $this->lastAttackTime) * $profile[1]));
		$this->lastAttackTime = $now;
		$damage = $profile[0] * (0.2 + 0.8 * $strength * $strength);
		$falling = !$this->onGround and !$this->sprinting
			and $this->fallStartY !== null and $this->position[1] < $this->fallStartY - 0.1;
		if($falling and $strength > 0.848){
			$damage *= 1.5;
		}
		$damage += $this->enchantDamageBonus($target);
		//力量/虚弱效果:每级 +3/-4(与 PE 近战同数值),下限 0
		$amp = $this->commandEffectAmplifier(\pocketmine\entity\Effect::STRENGTH);
		if($amp >= 0){
			$damage += 3.0 * ($amp + 1);
		}
		$amp = $this->commandEffectAmplifier(\pocketmine\entity\Effect::WEAKNESS);
		if($amp >= 0){
			$damage -= 4.0 * ($amp + 1);
		}
		return max(0.0, $damage);
	}

	/**
	 * 攻击距离校验:眼睛(y+1.62)到目标中心(y+0.9)。
	 * 原版生存触及 3 格,加 1.5 格延迟/移动容忍 = 4.5;创造 5+1.5=6.5。
	 * (旧实现脚对脚 8 格,远超原版且与 PE 客户端实际触及不一致。)
	 */
	private function attackInRange(float $tx, float $ty, float $tz) : bool{
		$dx = $tx - $this->position[0];
		$dy = ($ty + 0.9) - ($this->position[1] + 1.62);
		$dz = $tz - $this->position[2];
		$limit = $this->gamemode === 1 ? 6.5 : 4.5;
		return $dx * $dx + $dy * $dy + $dz * $dz <= $limit * $limit;
	}

	/**
	 * 本客户端攻击一个实体(use_entity 0x10,mouse=2)
	 */
	private function handleAttackEntity(int $targetEid){
		$level = $this->level();
		if($level === null or $this->dead){
			return;
		}
		$target = $this->interface->getSessionByEntityId($targetEid);
		if($target !== null and $target !== $this){
			//Java→Java:同维度校验(此前可隔维度打人)+攻击距离+PvP/难度开关
			$server = Server::getInstance();
			if($target->getLevel() !== $this->getLevel()
				or !$this->attackInRange($target->position[0], $target->position[1], $target->position[2]) or $target->dead
				or $server->getConfigBoolean("pvp", true) !== true or $server->getDifficulty() === 0){
				return;
			}
			//挥臂动画广播给所有 Java 会话
			foreach($server->getInterfaces() as $interface){
				if($interface instanceof JavaInterface){
					$interface->broadcastJavaAnimation($this);
				}
			}
			$heldName = JavaBlockMap::itemIdToName(($this->inventory[36 + $this->heldSlot][0] ?? 0)) ?? "";
			$target->damage($this->computeJavaAttackDamage($target), "被 " . $this->username . " 击杀了", "generic",
				$this->position, substr($heldName, -4) === "_axe");
			return;
		}
		//PE 玩家:找实体 id 对应玩家
		foreach(Server::getInstance()->getOnlinePlayers() as $pePlayer){
			if($pePlayer->getId() === $targetEid){
				//Java→PE:同维度校验+与 PE 原生 INTERACT 一致的距离/PvP/存活/创造规则
				$server = Server::getInstance();
					if($pePlayer->getLevel() !== $this->getLevel()
						or !$this->attackInRange($pePlayer->x, $pePlayer->y, $pePlayer->z)
						or !$pePlayer->isAlive()
						or $pePlayer->isCreative()
						or $server->getConfigBoolean("pvp", true) !== true
						or $server->getDifficulty() === 0){
						return;
					}
					$dmg = $this->computeJavaAttackDamage($pePlayer);
					$event = new \pocketmine\event\entity\EntityDamageEvent(
						$pePlayer, \pocketmine\event\entity\EntityDamageEvent::CAUSE_ENTITY_ATTACK, $dmg
					);
					$event->javaAttackerPos = $this->position;
					$heldName = JavaBlockMap::itemIdToName(($this->inventory[36 + $this->heldSlot][0] ?? 0)) ?? "";
					$event->javaAttackerAxe = substr($heldName, -4) === "_axe";
					$pePlayer->attack($dmg, $event);
					$this->applyHitEnchants($pePlayer);
					return;
			}
		}
		//PE 生物/实体(Java 攻 PE 世界的怪);伤害按手持武器
			if($level !== null){
				$entity = $level->getEntity($targetEid);
				if($entity !== null and !($entity instanceof \pocketmine\Player) and !$entity->closed){
					if(!$this->attackInRange($entity->x, $entity->y, $entity->z) or !$entity->isAlive()){
						return;
					}
					$dmg = $this->computeJavaAttackDamage($entity);
						$event = new \pocketmine\event\entity\EntityDamageEvent(
							$entity, \pocketmine\event\entity\EntityDamageEvent::CAUSE_ENTITY_ATTACK, $dmg
						);
					$entity->attack($dmg, $event);
					$this->applyHitEnchants($entity);
				}
			}
	}

	public function sendPacket(int $id, string $payload){
		if($this->closed){
			return;
		}
		//每包必经:调试开关只读一次环境变量并缓存(改开关需重启,与启动脚本用法一致)
		static $debugTx = null;
		static $dumpDir = null;
		if($debugTx === null){
			$debugTx = getenv("GENISYS_JAVA_DEBUG") === "1";
			$dumpDir = getenv("GENISYS_JAVA_DUMP");
		}
		if($debugTx){
			Server::getInstance()->getLogger()->info("[Java][tx] " . ($this->username ?? "?") . " 0x" . dechex($id) . " len=" . strlen($payload));
		}
		if($dumpDir !== false and $dumpDir !== "" and ($this->username ?? "") !== ""){
			static $seq = 0;
			@file_put_contents($dumpDir . "/" . sprintf("%03d_0x%02x.bin", $seq++, $id), $payload);
		}
		$this->interface->writePackets($this->sessionId, JavaFraming::encodePacket($id, $payload, $this->compressionThreshold));
	}

	/**
	 * login 阶段断开:发 Disconnect(0x00, chat JSON)后关闭
	 */
	public function disconnect(string $reason){
		if($this->closed){
			return;
		}
		Server::getInstance()->getLogger()->warning("[Java][disconnect] {$this->username} state={$this->state} reason=$reason");
		foreach(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 6) as $i => $f){
			Server::getInstance()->getLogger()->warning("    #$i " . (isset($f["class"]) ? $f["class"] . $f["type"] : "") . $f["function"] . " @ " . (isset($f["file"]) ? $f["file"] : "?") . ":" . (isset($f["line"]) ? $f["line"] : "?"));
		}
		if($this->state === self::STATE_LOGIN or $this->state === self::STATE_HANDSHAKING){
			$body = new JavaBinaryStream();
			$body->writeString(json_encode(["text" => $reason], JSON_UNESCAPED_UNICODE));
			$this->sendPacket(0x00, $body->getBuffer());
		}else{
			//PLAY 状态也必须发 kick_disconnect(0x19),否则原版客户端只看到连接被重置
			$body = new JavaBinaryStream();
			$body->writeString(json_encode(["text" => $reason], JSON_UNESCAPED_UNICODE));
			$this->sendPacket(0x19, $body->getBuffer());
		}
		$this->close();
	}

	public function close(){
		if($this->closed){
			return;
		}
		$this->closed = true;
		//打开中的窗口内容落盘/退回 + 熔炉刷回 + 玩家数据保存,防物品丢失或复制。
		//统一走 closeWindow:箱子/酿造台合并写回、附魔/铁砧临时槽退回、
		//合成网格与 carried 退回背包;酿造台 save 已清空 tempSlots 不会重复退回。
		try{
			if($this->windowId !== 0){
				$this->closeWindow();
			}else{
				foreach($this->craftGrid as $item){
					if($item !== null){
						$this->addToInventory($item);
					}
				}
				$this->craftGrid = array_fill(0, 9, null);
				if($this->carriedItem !== null){
					$this->addToInventory($this->carriedItem);
					$this->carriedItem = null;
				}
			}
			$this->flushFurnaces();
			$this->savePlayerData();
		}catch(\Throwable $e){
			Server::getInstance()->getLogger()->warning("[Java] close cleanup failed for {$this->username}: " . $e->getMessage());
		}
		if($this->commandSender !== null){
			$this->commandSender->closePermissions();
		}
		$this->releaseAllContainerLocks();
		try{
			$this->dismountPeEntity();
		}catch(\Throwable $e){
		}
		//注销全部 ChunkLoader(防内存泄漏)
		$level = $this->getLevel();
		if($level !== null){
			foreach(array_keys($this->sentChunks) as $key){
				list($kx, $kz) = explode(",", $key);
				$level->unregisterChunkLoader($this, (int)$kx, (int)$kz);
			}
		}
		$this->sentChunks = [];
		$this->despawnFromPe();
		$this->interface->closeSession($this->sessionId, "connection closed");
	}
}
