<?php

/*
 *
 *  _____   _____   __   _   _   _____  __    __  _____
 * /  ___| | ____| |  \ | | | | /  ___/ \ \  / / /  ___/
 * | |     | |__   |   \| | | | | |___   \ \/ /  | |___
 * | |  _  |  __|  | |\   | | | \___  \   \  /   \___  \
 * | |_| | | |___  | | \  | | |  ___| |   / /     ___| |
 * \_____/ |_____| |_|  \_| |_| /_____/  /_/     /_____/
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author iTX Technologies
 * @link https://mcper.cn
 *
 */

namespace pocketmine\item;

use pocketmine\entity\Effect;

class Potion extends Item{
	
	const WATER_BOTTLE = 0;
	const AWKWARD = 4;
	const THICK = 3;
	const MUNDANE_EXTENDED = 2;
	const MUNDANE = 1;
	
	const REGENERATION = 28;
	const REGENERATION_T = 29;
	const REGENERATION_TWO = 30;
	
	const SPEED = 14;
	const SPEED_T = 15;
	const SPEED_TWO = 16;
	
	const FIRE_RESISTANCE = 12;
	const FIRE_RESISTANCE_T = 13;
	
	const HEALING = 21;
	const HEALING_TWO = 22;
	
	const NIGHT_VISION = 5;
	const NIGHT_VISION_T = 6;
	
	const STRENGTH = 31;
	const STRENGTH_T = 32;
	const STRENGTH_TWO = 33;
	
	const LEAPING = 9;
	const LEAPING_T = 10;
	const LEAPING_TWO = 11;
	
	const WATER_BREATHING = 19;
	const WATER_BREATHING_T = 20;
	
	const INVISIBILITY = 7;
	const INVISIBILITY_T = 8;
	
	const POISON = 25;
	const POISON_T = 26;
	const POISON_TWO = 27;
	
	const WEAKNESS = 34;
	const WEAKNESS_T = 35;
	
	const SLOWNESS = 17;
	const SLOWNESS_T = 18;
	
	const HARMING = 23;
	const HARMING_TWO = 24;

	static $POTION_LIST = [
		self::WATER_BOTTLE => self::WATER_BOTTLE,
		self::MUNDANE => self::MUNDANE,
		self::MUNDANE_EXTENDED => self::MUNDANE_EXTENDED,
		self::THICK => self::THICK,
		self::AWKWARD => self::AWKWARD,

		self::REGENERATION => self::REGENERATION,
		self::REGENERATION_T => self::REGENERATION_T,
		self::REGENERATION_TWO => self::REGENERATION_TWO,

		self::SPEED => self::SPEED,
		self::SPEED_T => self::SPEED_T,
		self::SPEED_TWO => self::SPEED_TWO,

		self::FIRE_RESISTANCE => self::FIRE_RESISTANCE,
		self::FIRE_RESISTANCE_T => self::FIRE_RESISTANCE_T,

		self::HEALING => self::HEALING,
		self::HEALING_TWO => self::HEALING_TWO,

		self::NIGHT_VISION => self::NIGHT_VISION,
		self::NIGHT_VISION_T => self::NIGHT_VISION_T,

		self::STRENGTH => self::STRENGTH,
		self::STRENGTH_T => self::STRENGTH_T,
		self::STRENGTH_TWO => self::STRENGTH_TWO,

		self::LEAPING => self::LEAPING,
		self::LEAPING_T => self::LEAPING_T,
		self::LEAPING_TWO => self::LEAPING_TWO,

		self::WATER_BREATHING => self::WATER_BREATHING,
		self::WATER_BREATHING_T => self::WATER_BREATHING_T,

		self::INVISIBILITY => self::INVISIBILITY,
		self::INVISIBILITY_T => self::INVISIBILITY_T,
		
		self::POISON => self::POISON,
		self::POISON_T => self::POISON_T,
		self::POISON_TWO => self::POISON_TWO,

		self::WEAKNESS => self::WEAKNESS,
		self::WEAKNESS_T => self::WEAKNESS_T,

		self::SLOWNESS => self::SLOWNESS,
		self::SLOWNESS_T => self::SLOWNESS_T,

		self::HARMING => self::HARMING,
		self::HARMING_TWO => self::HARMING_TWO,
	];
	
	public function __construct($meta = 0, $count = 1){
		parent::__construct(self::POTION, $meta, $count, $this->getNameByMeta($meta));
	}

	public static function getColor(int $meta){
		return Effect::getEffect(self::getEffectId($meta))->getColor();
	}

	public function getMaxStackSize() : int{
		return 1;
	}

	public static function getEffectId(int $meta) : int{
		switch($meta){
			case self::INVISIBILITY:
			case self::INVISIBILITY_T:
				return Effect::INVISIBILITY;
			case self::LEAPING:
			case self::LEAPING_T:
			case self::LEAPING_TWO:
				return Effect::JUMP;
			case self::FIRE_RESISTANCE:
			case self::FIRE_RESISTANCE_T:
				return Effect::FIRE_RESISTANCE;
			case self::SPEED:
			case self::SPEED_T:
			case self::SPEED_TWO:
				return Effect::SPEED;
			case self::SLOWNESS:
			case self::SLOWNESS_T:
				return Effect::SLOWNESS;
			case self::WATER_BREATHING:
			case self::WATER_BREATHING_T:
				return Effect::WATER_BREATHING;
			case self::HARMING:
			case self::HARMING_TWO:
				return Effect::HARMING;
			case self::POISON:
			case self::POISON_T:
			case self::POISON_TWO:
				return Effect::POISON;
			case self::HEALING:
			case self::HEALING_TWO:
				return Effect::HEALING;
			case self::NIGHT_VISION:
			case self::NIGHT_VISION_T:
				return Effect::NIGHT_VISION;
			case self::REGENERATION:
			case self::REGENERATION_T:
			case self::REGENERATION_TWO:
				return Effect::REGENERATION;
			default:
				return Effect::WATER_BREATHING;
		}
	}
	
	/**
	 * 药水 meta -> [效果 id, amplifier, 时长 tick];无效果返回 null。
	 * 供滞留药水区域云/药箭复用(时长为喷溅版量级,调用方自行缩放)。
	 */
	public static function effectForMeta(int $meta) : ?array{
		$table = [
			self::NIGHT_VISION => [Effect::NIGHT_VISION, 0, 3600],
			self::NIGHT_VISION_T => [Effect::NIGHT_VISION, 0, 7200],
			self::INVISIBILITY => [Effect::INVISIBILITY, 0, 3600],
			self::INVISIBILITY_T => [Effect::INVISIBILITY, 0, 7200],
			self::LEAPING => [Effect::JUMP, 0, 3600],
			self::LEAPING_T => [Effect::JUMP, 0, 7200],
			self::LEAPING_TWO => [Effect::JUMP, 1, 1800],
			self::FIRE_RESISTANCE => [Effect::FIRE_RESISTANCE, 0, 3600],
			self::FIRE_RESISTANCE_T => [Effect::FIRE_RESISTANCE, 0, 7200],
			self::SPEED => [Effect::SPEED, 0, 3600],
			self::SPEED_T => [Effect::SPEED, 0, 7200],
			self::SPEED_TWO => [Effect::SPEED, 1, 1800],
			self::SLOWNESS => [Effect::SLOWNESS, 0, 1200],
			self::SLOWNESS_T => [Effect::SLOWNESS, 0, 4800],
			self::WATER_BREATHING => [Effect::WATER_BREATHING, 0, 3600],
			self::WATER_BREATHING_T => [Effect::WATER_BREATHING, 0, 7200],
			self::POISON => [Effect::POISON, 0, 900],
			self::POISON_T => [Effect::POISON, 0, 2400],
			self::POISON_TWO => [Effect::POISON, 1, 440],
			self::REGENERATION => [Effect::REGENERATION, 0, 900],
			self::REGENERATION_T => [Effect::REGENERATION, 0, 2400],
			self::REGENERATION_TWO => [Effect::REGENERATION, 1, 440],
			self::STRENGTH => [Effect::STRENGTH, 0, 3600],
			self::STRENGTH_T => [Effect::STRENGTH, 0, 7200],
			self::STRENGTH_TWO => [Effect::STRENGTH, 1, 1800],
			self::WEAKNESS => [Effect::WEAKNESS, 0, 1800],
			self::WEAKNESS_T => [Effect::WEAKNESS, 0, 4800],
			self::HEALING => [Effect::HEALING, 0, 1],
			self::HEALING_TWO => [Effect::HEALING, 1, 1],
			self::HARMING => [Effect::HARMING, 0, 1],
			self::HARMING_TWO => [Effect::HARMING, 1, 1],
		];
		return $table[$meta] ?? null;
	}

	public function getNameByMeta(int $meta) : string{
		switch($meta){
			case self::WATER_BOTTLE:
				return "Water Bottle"; 
			case self::MUNDANE:
			case self::MUNDANE_EXTENDED:
				return "Mundane Potion";
			case self::THICK:
				return "Thick Potion";
			case self::AWKWARD:
				return "Awkward Potion";
			case self::INVISIBILITY:
			case self::INVISIBILITY_T:
				return "Potion of Invisibility";
			case self::LEAPING:
			case self::LEAPING_T:
				return "Potion of Leaping";
			case self::LEAPING_TWO:
				return "Potion of Leaping II";
			case self::FIRE_RESISTANCE:
			case self::FIRE_RESISTANCE_T:
				return "Potion of Fire Resistance";
			case self::SPEED:
			case self::SPEED_T:
				return "Potion of Speed";
			case self::SPEED_TWO:
				return "Potion of Speed II";
			case self::SLOWNESS:
			case self::SLOWNESS_T:
				return "Potion of Slowness";
			case self::WATER_BREATHING:
			case self::WATER_BREATHING_T:
				return "Potion of Water Breathing";
			case self::HARMING:
				return "Potion of Harming";
			case self::HARMING_TWO:
				return "Potion of Harming II";
			case self::POISON:
			case self::POISON_T:
				return "Potion of Poison";
			case self::POISON_TWO:
				return "Potion of Poison II";
			case self::HEALING:
				return "Potion of Healing";
			case self::HEALING_TWO:
				return "Potion of Healing II";
			case self::NIGHT_VISION:
			case self::NIGHT_VISION_T:
				return "Potion of Night Vision";
			case self::STRENGTH:
			case self::STRENGTH_T:
				return "Potion of Strength";
			case self::STRENGTH_TWO:
				return "Potion of Strength II";
			case self::REGENERATION:
			case self::REGENERATION_T:
				return "Potion of Regeneration";
			case self::REGENERATION_TWO:
				return "Potion of Regeneration II";
			case self::WEAKNESS:
			case self::WEAKNESS_T:
				return "Potion of Weakness";
			default:
				return "Potion";
		}
	}
	
}
