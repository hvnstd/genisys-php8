<?php

namespace pocketmine\entity;

/**
 * 尸壳:僵尸变体。PE 端借僵尸模型(NETWORK_ID 32),
 * 白天不燃烧,命中附加饥饿效果(见 ai/ZombieAI)。
 * ZombieAI 以 NETWORK_ID == 32 识别目标,尸壳自动被其驱动。
 * Java 端真身 husk 需等 JavaEntityMap 按实体类重构后生效,
 * 映射条目已预留在 JavaEntityMap::PE_CLASS_VARIANTS。
 */
class Husk extends Zombie{

	public function getName() : string{
		return "Husk";
	}

	//spawnTo / getDrops 沿用 Zombie(僵尸模型,腐肉等掉落与原版一致)
}
