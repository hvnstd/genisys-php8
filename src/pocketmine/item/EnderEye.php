<?php

namespace pocketmine\item;

/**
 * 末影之眼:canonical id 1012,PE 线缆替身为原生 381,Java 真身 ender_eye。
 * 右键末地传送门框架放入眼睛(见 EndPortalFrame::onActivate)。
 */
class EnderEye extends Item{
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::ENDER_EYE, 0, $count, "Eye of Ender");
	}
}
