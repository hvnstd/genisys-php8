<?php

/*
 * 深度审计(维度/伤害)回归:
 * 1. 跨维度过滤(爆炸/攻击/spawn/move/equipment/切维度观察者通知)
 * 2. 末地战斗状态持久化(end_fight.json,龙蛋仅展示,水晶不重复刷)
 * 3. Java 死亡掉落 keepInventory/创造豁免/无敌帧补差
 * 4. 伤害管线(Java 盔甲+磨损,PE EPF+锋利,吸收血池,commandEffects 结算)
 * 5. Java 维度/出生点持久化,床,teleport 切维度,虚空,PE fromPos
 * 6. 龙俯冲含 Java 会话,龙/水晶效果 tick,PE 末地门冷却
 * 运行: php tools-port/test-deep-audit-dimensions.php(无需服务端)
 */

$fail = 0;
function check(string $name, bool $cond){
	global $fail;
	echo ($cond ? "PASS " : "FAIL ") . $name . "\n";
	if(!$cond){
		$fail++;
	}
}

$root = __DIR__ . "/..";
$src = function(string $rel) use ($root) : string{
	return (string)file_get_contents($root . "/" . $rel);
};
$has = function(string $hay, string $needle) : bool{
	return strpos($hay, $needle) !== false;
};

$ji = $src("src/pocketmine/network/java/JavaInterface.php");
$js = $src("src/pocketmine/network/java/JavaSession.php");
$player = $src("src/pocketmine/Player.php");
$dragon = $src("src/pocketmine/entity/EnderDragon.php");
$crystal = $src("src/pocketmine/entity/EndCrystal.php");
$entity = $src("src/pocketmine/entity/Entity.php");
$living = $src("src/pocketmine/entity/Living.php");
$ede = $src("src/pocketmine/event/entity/EntityDamageEvent.php");

//---- 1. 跨维度过滤 ----
check("onPeExplosion 带 level 参数", $has($ji, "function onPeExplosion(float \$x, float \$y, float \$z, float \$radius, \$level = null)"));
check("Explosion 传 level", $has($src("src/pocketmine/level/Explosion.php"), "onPeExplosion((float)\$this->source->x, (float)\$this->source->y, (float)\$this->source->z, (float)\$this->size, \$this->level)"));
check("onPeAttack 校验 level+距离", $has($js, "\$attacker->getLevel() !== \$this->getLevel()") and $has($js, "\$dx * \$dx + \$dy * \$dy + \$dz * \$dz > 64.0"));
check("Java攻击两分支 level 校验", $has($js, "\$target->getLevel() !== \$this->getLevel()") and $has($js, "\$pePlayer->getLevel() !== \$this->getLevel()"));
foreach(["broadcastJavaMove", "broadcastJavaAnimation", "broadcastJavaEquipment", "broadcastJavaHandActive"] as $fn){
	$pos = strpos($ji, "function $fn");
	check("$fn 按 level 过滤", $pos !== false and strpos(substr($ji, $pos, 400), "getLevel() === \$from->getLevel()") !== false);
}
check("onPlayReady 跨维度只补列表", $has($ji, "spawnJavaPlayer(\$session, true, \$sameLevel)"));
check("PE 实体广播 peObservers 过滤", substr_count($js, "broadcastPacket(\$this->peObservers()") >= 5);
check("switchDimension 通知观察者", substr_count($js, "notifyObserversDimensionChange(\$oldLevel, \$this->getLevel())") >= 2);
check("notify 旧维度 despawn 新维度 spawn", $has($js, "despawnJavaEntityOnly(\$this)") and $has($js, "spawnJavaPlayer(\$this, false, true)"));
check("tickWorld 跨维度 PE 销毁实体", $has($js, "despawnNamedEntityOnly(\$pePlayer)"));
check("天气按 level 过滤", $has($ji, "function broadcastWeather(bool \$raining, \$level = null)"));

//---- 2. 末地战斗状态 ----
check("战斗状态 JSON 文件", $has($dragon, '"end_fight.json"') and $has($dragon, '"dragonAlive"') and $has($dragon, '"crystals"') and $has($dragon, '"defeated"'));
$ensurePos = strpos($dragon, "function ensureFight");
$ensureBody = substr($dragon, $ensurePos, 1600);
check("ensureFight 读状态不扫实体", strpos($ensureBody, "getEntities") === false and $has($ensureBody, "fightState(\$level)"));
check("ensureFight 已记账水晶不重复刷", $has($ensureBody, "in_array(\$i, \$state[\"crystals\"], true)"));
$defPos = strpos($dragon, "function isDefeated");
check("isDefeated 认状态不认方块", strpos(substr($dragon, $defPos, 300), "getBlockIdAt") === false);
check("龙死落盘 defeated", $has($dragon, "\$state[\"defeated\"] = true;"));
check("水晶爆销账", $has($crystal, "EnderDragon::onCrystalDestroyed"));

//---- 3/4. 死亡/创造/无敌帧/伤害管线 ----
check("Java 死亡掉落对齐 keepInventory", $has($js, "!\$server->keepInventory") and $has($js, "dropItem(new \\pocketmine\\math\\Vector3("));
check("Java 死亡经验清零", $has($js, "min(\$this->exp, 100)") and $has($js, "\$this->exp = 0;"));
check("Java 创造豁免(虚空除外)", $has($js, "\$this->gamemode === 1 and \$cause !== \"void\""));
check("Java 无敌帧 0.5s 补差", $has($js, "\$now - \$this->lastHurtTime < 0.5") and $has($js, "\$dealt = \$amount - \$this->lastHurtAmount;"));
check("PE Living 无敌帧补差", $has($living, "(\$final - \$lastFinal) / \$final"));
check("Java 盔甲减伤+磨损", $has($js, "1.0 - 0.04 * min(20, \$points)") and $has($js, "function wearArmor()"));
check("PE 保护 EPF", $has($ede, "MODIFIER_ENCHANTMENT_PROTECTION") and $has($ede, "min(20, \$epf) / 25.0"));
check("PE 锋利/亡灵/节肢", $has($player, "TYPE_WEAPON_SHARPNESS") and $has($player, "TYPE_WEAPON_SMITE") and $has($player, "TYPE_WEAPON_ARTHROPODS"));
check("PE 吸收血池结算", $has($entity, "absorptionHealth") and $has($entity, "\$absorbed = min(\$this->absorptionHealth"));
check("Java 吸收血池结算", $has($js, "\$absorbed = min(\$this->absorptionHealth, \$amount);"));
check("commandEffects tick 结算", $has($js, "function tickCommandEffects()") and $has($js, "Effect::REGENERATION") and $has($js, "Effect::POISON") and $has($js, "Effect::WITHER"));
check("抗性/抗火/力量/虚弱结算", $has($js, "Effect::DAMAGE_RESISTANCE") and $has($js, "Effect::FIRE_RESISTANCE") and $has($js, "Effect::STRENGTH") and $has($js, "Effect::WEAKNESS"));

//---- 5. 维度/出生点持久化 ----
check("Java 存档 level+spawnLevel", $has($js, '"level" => $saveLevel') and $has($js, '"spawnLevel" => $this->customSpawnLevel'));
check("Java 读档恢复维度", $has($js, "savedLevelName") and $has($js, "getLevelByName(\$this->savedLevelName)"));
check("setSpawnPoint 带 level", $has($js, "customSpawnLevel = \$level !== null ? \$level->getFolderName()"));
check("Java 床设出生点", $has($js, "function interactSleep(int \$x") and $has($js, "Respawn point set"));
check("PE 床白天设出生点", $has($src("src/pocketmine/block/Bed.php"), "\$player->setSpawn(new \\pocketmine\\level\\Position"));
check("teleport 跨维度走 switchDimension", $has($js, "\$targetLevel !== \$this->getLevel()") and $has($js, "\$this->switchDimension(\$targetLevel === \$default ? null : \$targetLevel,"));
check("虚空统一伤害", $has($js, "\$this->damage(4.0, \"掉进了虚空\", \"void\")"));
check("PE fromPos 持久化", $has($player, '"FromLevel"') and $has($player, "namedtag->FromLevel"));
check("PE 下界返回区块 >>4", $has($player, "((int)floor(\$this->fromPos->x)) >> 4"));
check("下界维度 codec+名称", $has($src("src/pocketmine/network/java/JavaCodec.php"), '"minecraft:the_nether", 2') and $has($js, '"minecraft:the_nether"'));

//---- 6. 龙/水晶/门冷却 ----
check("龙 nearestPlayer 含 Java 会话", $has($dragon, "getSessions()") and $has($dragon, "\$session->getLevel() !== \$this->level"));
check("龙效果 tick 子集", $has($dragon, "function tickEffectsSubset"));
check("水晶效果 tick 子集", $has($crystal, "canTick()") and $has($crystal, "applyEffect(\$this)"));
check("PE 末地门冷却", $has($player, "endPortalCooldownUntilTick"));

//---- 功能:盔甲点数表(桩 ChunkLoader 后加载真实 JavaSession) ----
eval("namespace pocketmine\\level; interface ChunkLoader {}");
require $root . "/src/pocketmine/network/java/JavaSession.php";
use pocketmine\network\java\JavaSession;
check("钻石套 20 点", JavaSession::armorPointsForName("diamond_helmet") + JavaSession::armorPointsForName("diamond_chestplate")
	+ JavaSession::armorPointsForName("diamond_leggings") + JavaSession::armorPointsForName("diamond_boots") === 20);
check("皮革套 7 点/鞘翅 0 点", JavaSession::armorPointsForName("leather_helmet") + JavaSession::armorPointsForName("leather_chestplate")
	+ JavaSession::armorPointsForName("leather_leggings") + JavaSession::armorPointsForName("leather_boots") === 7
	and JavaSession::armorPointsForName("elytra") === 0 and JavaSession::armorPointsForName(null) === 0);

//---- 功能:末地战斗状态(桩依赖后加载真实 EnderDragon) ----
eval('
namespace pocketmine\math; class Vector3 { public $x,$y,$z; function __construct($x=0,$y=0,$z=0){$this->x=$x;$this->y=$y;$this->z=$z;} }
namespace pocketmine\block; class Block { const OBSIDIAN=49; const END_STONE=121; public static function get($id,$meta=0){ return new self; } }
namespace pocketmine\level\generator; class End { const PILLARS=[[42,0,76],[0,42,79],[-42,0,76],[0,-42,79]]; const EXIT_X=0; const EXIT_Y=69; const EXIT_Z=0; const SPAWN_X=100; const SPAWN_Y=65; const SPAWN_Z=0; }
namespace pocketmine\nbt\tag; class CompoundTag { function __construct($n="",$v=[]){} } class ListTag { function __construct($n="",$v=[]){} } class DoubleTag { function __construct($n="",$v=0){} } class FloatTag { function __construct($n="",$v=0){} }
namespace pocketmine\event\entity; class EntityDamageEvent { const CAUSE_FALL=4; const CAUSE_SUFFOCATION=3; const CAUSE_ENTITY_ATTACK=1; function getCause(){return 0;} function setCancelled(){} } class EntityDamageByEntityEvent extends EntityDamageEvent { function __construct($a=null,$b=null,$c=0,$d=0){} }
namespace pocketmine\network\protocol; class AddEntityPacket { public $eid,$type,$x,$y,$z,$speedX,$speedY,$speedZ,$yaw,$pitch,$metadata; }
namespace pocketmine; class Player { public $x=0,$y=0,$z=0; function dataPacket($p){} function isAlive(){return true;} function distanceSquared($o){return 0;} }
namespace pocketmine\scheduler; class FileWriteTask { public static function writeAtomically($path,$data){ return file_put_contents($path,$data) !== false; } }
namespace pocketmine\level;
class FakeProvider { private $path; function __construct($p){$this->path=$p;} function getPath(){return $this->path;} }
class Level {
	public $provider; public $blocks=[]; public $spawned=[];
	function __construct($path){ $this->provider=new FakeProvider($path); }
	function getProvider(){ return $this->provider; }
	function getId(){ return spl_object_id($this); }
	function getBlockIdAt($x,$y,$z){ return $this->blocks["$x,$y,$z"][0] ?? 0; }
	function getBlockDataAt($x,$y,$z){ return $this->blocks["$x,$y,$z"][1] ?? 0; }
	function getChunk($x,$z){ return new \stdClass; }
	function loadChunk($x,$z,$g=false){}
	function getServer(){ return null; }
	function getPlayers(){ return []; }
	function getEntities(){ return []; }
	function setBlock($pos,$block,$a=false,$b=false){}
}
namespace pocketmine\entity;
class Entity { public static $created=[]; public static function createEntity($name,$chunk,$nbt){ self::$created[]=$name; return new class { function spawnToAll(){} }; } }
class Monster { public $level; function initEntity(){} function spawnTo(\pocketmine\Player $p){} function attack($d, \pocketmine\event\entity\EntityDamageEvent $s){} function onUpdate($t){return true;} function kill(){} function getLevel(){return $this->level;} function getEffects(){return [];} function removeEffect($id){} }
');
require $root . "/src/pocketmine/entity/EnderDragon.php";
use pocketmine\entity\EnderDragon;
use pocketmine\entity\Entity as StubEntity;
use pocketmine\level\Level as StubLevel;

$tmpBase = sys_get_temp_dir() . "/genisys-dim-test-" . getmypid();
@mkdir($tmpBase, 0777, true);

//旧存档迁移:有龙蛋标记 -> defeated;挖掉龙蛋后仍 defeated(状态为准)
$dir1 = $tmpBase . "/a/"; @mkdir($dir1, 0777, true);
$lvl1 = new StubLevel($dir1);
$lvl1->blocks["0,73,0"] = [121, 1]; //EXIT_Y+4 龙蛋载体
check("旧存档龙蛋迁移为 defeated", EnderDragon::isDefeated($lvl1) === true);
check("迁移写 end_fight.json", is_file($dir1 . "end_fight.json"));
$lvl1->blocks = [];
check("挖龙蛋不复活战斗", EnderDragon::isDefeated($lvl1) === true);

//新战斗:ensureFight 刷龙+全部水晶,重复调用不重复刷
$dir2 = $tmpBase . "/b/"; @mkdir($dir2, 0777, true);
$lvl2 = new StubLevel($dir2);
StubEntity::$created = [];
EnderDragon::ensureFight($lvl2);
$state2 = EnderDragon::fightState($lvl2);
check("ensureFight 刷龙+水晶并记账", $state2["dragonAlive"] === true and count($state2["crystals"]) === 4
	and count(StubEntity::$created) === 5);
EnderDragon::ensureFight($lvl2);
check("ensureFight 重复调用不重复刷", count(StubEntity::$created) === 5);
EnderDragon::onCrystalDestroyed($lvl2, 42.5, 0.5);
check("水晶销账", EnderDragon::crystalCount($lvl2) === 3);
$onDisk = json_decode((string)file_get_contents($dir2 . "end_fight.json"), true);
check("状态落盘字段齐全", ($onDisk["dragonAlive"] ?? null) === true and ($onDisk["defeated"] ?? null) === false
	and count($onDisk["crystals"] ?? []) === 3);

//龙蛋仅展示:状态 defeated=false 时放龙蛋不算击败
$dir3 = $tmpBase . "/c/"; @mkdir($dir3, 0777, true);
file_put_contents($dir3 . "end_fight.json", json_encode(["dragonAlive" => true, "crystals" => [0, 1], "defeated" => false]));
$lvl3 = new StubLevel($dir3);
$lvl3->blocks["0,73,0"] = [121, 1];
check("手放龙蛋不算击败", EnderDragon::isDefeated($lvl3) === false);
check("状态水晶数读盘", EnderDragon::crystalCount($lvl3) === 2);

echo $fail === 0 ? "ALL PASSED\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
