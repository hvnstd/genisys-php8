<?php

/*
 * JavaEntityMap 类键重构回归测试(离线,不启动服务端)
 * 运行: php tools-port/test-java-entity-map.php
 * 验证:①现有实体类经 CLASS_MAP 与经 PE_NETWORK 映射结果完全一致(无回归)
 *      ②借模型新实体注册后 Java 端显示真身,未注册时兜底借的 id
 *      ③刷怪蛋 meta 对照访问器与旧 PE_NETWORK 直查一致
 */

namespace pocketmine{
	//stub:JavaEntityMap::init() 只需要 getFilePath()
	class Server{
		private static $instance;
		public static function getInstance(){
			if(self::$instance === null){
				self::$instance = new Server();
			}
			return self::$instance;
		}
		public function getFilePath(){
			return dirname(__DIR__) . "/";
		}
	}
}

namespace pocketmine\entity{
	//stub 实体类:只带 NETWORK_ID,够 nameForEntity() 用
	class Zombie{ const NETWORK_ID = 32; }
	class ZombieVillager extends Zombie{ const NETWORK_ID = 44; }
	class Skeleton{ const NETWORK_ID = 34; }
	class Ghast{ const NETWORK_ID = 41; }
	class Human{ const NETWORK_ID = -1; }
	//借恶魂模型的新实体(未注册):NETWORK_ID 复用 41
	class FakeDragon extends Ghast{ const NETWORK_ID = 41; }
	//借骷髅模型、未注册、且 NETWORK_ID 故意写错位:应先命中 id 兜底
	class FakeHusk extends Zombie{ const NETWORK_ID = 32; }
	//无 id 兜底、靠父类注册
	class FakeZombieChild extends Zombie{ const NETWORK_ID = 999; }
}

namespace{
	require __DIR__ . "/../src/pocketmine/network/java/JavaEntityMap.php";

	use pocketmine\network\java\JavaEntityMap;

	$fail = 0;
	function check(string $name, bool $cond){
		global $fail;
		echo ($cond ? "PASS " : "FAIL ") . $name . "\n";
		if(!$cond){
			$fail++;
		}
	}

	echo "== 现有实体类:CLASS_MAP 与 PE_NETWORK 一致 ==\n";
	$scanned = 0;
	foreach(glob(__DIR__ . "/../src/pocketmine/entity/*.php") as $file){
		$src = file_get_contents($file);
		if(!preg_match('/class (\w+)/', $src, $cm) or !preg_match('/const NETWORK_ID = (-?\d+)/', $src, $nm)){
			continue;
		}
		$class = "pocketmine\\entity\\" . $cm[1];
		$networkId = (int)$nm[1];
		if($networkId < 0){
			check("$class 未映射(NETWORK_ID=$networkId)", !isset(JavaEntityMap::CLASS_MAP[$class]));
			continue;
		}
		$scanned++;
		//借模型变体:类键是真身,id键是借的本体,预期不一致
		$variants = [
			"pocketmine\\entity\\WitherSkeleton" => "wither_skeleton",
			"pocketmine\\entity\\Stray" => "stray",
			"pocketmine\\entity\\Husk" => "husk",
			"pocketmine\\entity\\Horse" => "horse",
			"pocketmine\\entity\\Donkey" => "donkey",
			"pocketmine\\entity\\Mule" => "mule",
			"pocketmine\\entity\\ArmorStand" => "armor_stand",
			"pocketmine\\entity\\ItemFrame" => "item_frame",
			"pocketmine\\entity\\Phantom" => "phantom",
			"pocketmine\\entity\\Piglin" => "piglin",
			"pocketmine\\entity\\PiglinBrute" => "piglin_brute",
			"pocketmine\\entity\\Hoglin" => "hoglin",
			"pocketmine\\entity\\Strider" => "strider",
			"pocketmine\\entity\\Wither" => "wither",
			"pocketmine\\entity\\WitherSkull" => "wither_skull",
			"pocketmine\\entity\\Shulker" => "shulker",
			"pocketmine\\entity\\ShulkerBullet" => "shulker_bullet",
			"pocketmine\\entity\\Pillager" => "pillager",
			"pocketmine\\entity\\Vindicator" => "vindicator",
			"pocketmine\\entity\\Evoker" => "evoker",
			"pocketmine\\entity\\Ravager" => "ravager",
			"pocketmine\\entity\\Vex" => "vex",
			"pocketmine\\entity\\Warden" => "warden",
			"pocketmine\\entity\\Guardian" => "guardian",
		];
		$expected = $variants[$class] ?? (JavaEntityMap::PE_NETWORK[$networkId] ?? null);
		check("$class($networkId) 类键=" . (JavaEntityMap::CLASS_MAP[$class] ?? "null") . " 期望=" . ($expected ?? "null"),
			(JavaEntityMap::CLASS_MAP[$class] ?? null) === $expected
			and $expected !== null);
	}
	check("扫描到 50 个带 NETWORK_ID 常量的实体类(变体继承父类 id)", $scanned === 50);
	check("CLASS_MAP 共 55 条", count(JavaEntityMap::CLASS_MAP) === 55);
	check("扫描到 45 个带 NETWORK_ID 常量的实体类(变体继承父类 id)", $scanned === 45);
	check("CLASS_MAP 共 53 条", count(JavaEntityMap::CLASS_MAP) === 53);
	check("扫描到 46 个带 NETWORK_ID 常量的实体类(变体继承父类 id)", $scanned === 46);
	check("CLASS_MAP 共 68 条", count(JavaEntityMap::CLASS_MAP) === 68);
	check("扫描到 51 个带 NETWORK_ID 常量的实体类(变体继承父类 id)", $scanned === 51);
	check("CLASS_MAP 共 55 条", count(JavaEntityMap::CLASS_MAP) === 55);
	check("PE_NETWORK 共 44 条(含女巫死映射 45)", count(JavaEntityMap::PE_NETWORK) === 44
		and JavaEntityMap::PE_NETWORK[45] === "witch");

	echo "== toJava(id) 旧行为不变 ==\n";
	$entities = json_decode(file_get_contents(__DIR__ . "/../src/pocketmine/resources/java1.19.2/entities.json"), true);
	$ids = [];
	foreach($entities as $e){
		$ids[$e["name"]] = (int)$e["internalId"];
	}
	foreach(JavaEntityMap::PE_NETWORK as $networkId => $name){
		check("toJava($networkId)=$name#" . $ids[$name], JavaEntityMap::toJava($networkId) === $ids[$name]);
	}
	check("toJava(999)=null", JavaEntityMap::toJava(999) === null);
	check("toJava(-1)=null", JavaEntityMap::toJava(-1) === null);

	echo "== nameForEntity / toJavaForEntity ==\n";
	check("Zombie => zombie", JavaEntityMap::nameForEntity(new \pocketmine\entity\Zombie()) === "zombie");
	check("ZombieVillager => zombie_villager(本类优先于父类)",
		JavaEntityMap::nameForEntity(new \pocketmine\entity\ZombieVillager()) === "zombie_villager");
	check("Human => null(不同步)", JavaEntityMap::nameForEntity(new \pocketmine\entity\Human()) === null);
	check("toJavaForEntity(Zombie) 与 toJava(32) 一致",
		JavaEntityMap::toJavaForEntity(new \pocketmine\entity\Zombie()) === JavaEntityMap::toJava(32));
	check("未注册借模型 FakeDragon => ghast(id 兜底)",
		JavaEntityMap::nameForEntity(new \pocketmine\entity\FakeDragon()) === "ghast");
	check("未注册 FakeHusk => zombie(id 兜底)",
		JavaEntityMap::nameForEntity(new \pocketmine\entity\FakeHusk()) === "zombie");
	check("FakeZombieChild => zombie(父类注册兜底)",
		JavaEntityMap::nameForEntity(new \pocketmine\entity\FakeZombieChild()) === "zombie");

	echo "== registerClass:借模型显示真身 ==\n";
	JavaEntityMap::registerClass("pocketmine\\entity\\FakeDragon", "ender_dragon");
	check("注册后 FakeDragon => ender_dragon",
		JavaEntityMap::nameForEntity(new \pocketmine\entity\FakeDragon()) === "ender_dragon");
	check("注册后 toJavaForEntity = ender_dragon 注册表 id",
		JavaEntityMap::toJavaForEntity(new \pocketmine\entity\FakeDragon()) === $ids["ender_dragon"]);
	check("Ghast 本身不受影响", JavaEntityMap::nameForEntity(new \pocketmine\entity\Ghast()) === "ghast");

	echo "== 刷怪蛋 meta 对照访问器 ==\n";
	foreach(JavaEntityMap::PE_NETWORK as $networkId => $name){
		check("nameForNetworkId($networkId)=$name / networkIdForName($name)=$networkId",
			JavaEntityMap::nameForNetworkId($networkId) === $name
			and JavaEntityMap::networkIdForName($name) === $networkId);
	}
	check("nameForNetworkId(999)=null", JavaEntityMap::nameForNetworkId(999) === null);
	check("networkIdForName(ender_dragon)=null(借模型不进蛋表)",
		JavaEntityMap::networkIdForName("ender_dragon") === null);

	echo $fail === 0 ? "ALL PASSED\n" : "$fail FAILED\n";
	exit($fail === 0 ? 0 : 1);
}
