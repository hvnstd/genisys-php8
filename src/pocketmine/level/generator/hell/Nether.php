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
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 * 
 *
*/

namespace pocketmine\level\generator\hell;

use pocketmine\block\Block;
use pocketmine\block\Gravel;
use pocketmine\block\Lava;
use pocketmine\block\NetherQuartzOre;
use pocketmine\block\Obsidian;
use pocketmine\block\SoulSand;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\biome\Biome;
use pocketmine\level\generator\biome\BiomeSelector;
use pocketmine\level\generator\Generator;

use pocketmine\level\generator\noise\Simplex;

use pocketmine\level\generator\object\OreType;
use pocketmine\level\generator\populator\GroundFire;
use pocketmine\level\generator\populator\NetherGlowStone;
use pocketmine\level\generator\populator\NetherLava;
use pocketmine\level\generator\populator\NetherOre;
use pocketmine\level\generator\populator\Populator;

use pocketmine\math\Vector3 as Vector3;
use pocketmine\utils\Random;

class Nether extends Generator{

	/** @var Populator[] */
	private $populators = [];
	/** @var ChunkManager */
	private $level;
	/** @var Random */
	private $random;
	private $waterHeight = 32;
	private $emptyHeight = 64;
	private $emptyAmplitude = 1;
	private $density = 0.5;
	private $bedrockDepth = 5;

	/** @var Populator[] */
	private $generationPopulators = [];
	/** @var Simplex */
	private $noiseBase;

	/** @var BiomeSelector */
	private $selector;

	private static $GAUSSIAN_KERNEL = null;
	private static $SMOOTH_SIZE = 2;

	public function __construct(array $options = []){
		if(self::$GAUSSIAN_KERNEL === null){
			self::generateKernel();
		}
	}

	private static function generateKernel(){
		self::$GAUSSIAN_KERNEL = [];

		$bellSize = 1 / self::$SMOOTH_SIZE;
		$bellHeight = 2 * self::$SMOOTH_SIZE;

		for($sx = -self::$SMOOTH_SIZE; $sx <= self::$SMOOTH_SIZE; ++$sx){
			self::$GAUSSIAN_KERNEL[$sx + self::$SMOOTH_SIZE] = [];

			for($sz = -self::$SMOOTH_SIZE; $sz <= self::$SMOOTH_SIZE; ++$sz){
				$bx = $bellSize * $sx;
				$bz = $bellSize * $sz;
				self::$GAUSSIAN_KERNEL[$sx + self::$SMOOTH_SIZE][$sz + self::$SMOOTH_SIZE] = $bellHeight * exp(-($bx * $bx + $bz * $bz) / 2);
			}
		}
	}

	public function getName() : string{
		return "Nether";
	}

	public function getWaterHeight() : int{
		return $this->waterHeight;
	}

	public function getSettings(){
		return [];
	}

	public function init(ChunkManager $level, Random $random){
		$this->level = $level;
		$this->random = $random;
		$this->random->setSeed($this->level->getSeed());
		$this->noiseBase = new Simplex($this->random, 4, 1 / 4, 1 / 64);
		$this->random->setSeed($this->level->getSeed());

		$ores = new NetherOre();
		$ores->setOreTypes([
			new OreType(new NetherQuartzOre(), 20, 16, 0, 128),
			new OreType(new SoulSand(), 5, 64, 0, 128),
			new OreType(new Gravel(), 5, 64, 0, 128),
			new OreType(new Lava(), 1, 16, 0, $this->waterHeight),
			//远古残骸(黑曜石载体 meta 1,Ore 放置时按 getDamage() 写 meta):
			//仿原版分布——每区块 2 条埋藏矿脉(1-3 块,y 8-22 深层最密)
			//+ 1 条稀有矿脉(1-2 块,y 8-119)。本生成器 y 上限 128,
			//且矿脉只替换下界岩,暴露面矿脉实际很少露出,符合原版稀有度。
			new OreType(new Obsidian(Obsidian::META_ANCIENT_DEBRIS), 2, 3, 8, 22),
			new OreType(new Obsidian(Obsidian::META_ANCIENT_DEBRIS), 1, 2, 8, 119),
		]);
		$this->populators[] = $ores;
		$this->populators[] = new NetherGlowStone();
		$groundFire = new GroundFire();
		$groundFire->setBaseAmount(1);
		$groundFire->setRandomAmount(1);
		$this->populators[] = $groundFire;
		$lava = new NetherLava();
		$lava->setBaseAmount(0);
		$lava->setRandomAmount(0);
		$this->populators[] = $lava;
	}

	public function generateChunk($chunkX, $chunkZ){
		$this->random->setSeed(0xdeadbeef ^ ($chunkX << 8) ^ $chunkZ ^ $this->level->getSeed());

		$noise = Generator::getFastNoise3D($this->noiseBase, 16, 128, 16, 4, 8, 4, $chunkX * 16, 0, $chunkZ * 16);

		$chunk = $this->level->getChunk($chunkX, $chunkZ);

		for($x = 0; $x < 16; ++$x){
			for($z = 0; $z < 16; ++$z){

				$biome = Biome::getBiome(Biome::HELL);
				$chunk->setBiomeId($x, $z, $biome->getId());
				$color = [0, 0, 0];
				$bColor = $biome->getColor();
				$color[0] += (($bColor >> 16) ** 2);
				$color[1] += ((($bColor >> 8) & 0xff) ** 2);
				$color[2] += (($bColor & 0xff) ** 2);

				$chunk->setBiomeColor($x, $z, $color[0], $color[1], $color[2]);

				for($y = 0; $y < 128; ++$y){
					if($y === 0 or $y === 127){
						$chunk->setBlockId($x, $y, $z, Block::BEDROCK);
						continue;
					}
					$noiseValue = (abs($this->emptyHeight - $y) / $this->emptyHeight) * $this->emptyAmplitude - $noise[$x][$z][$y];
					$noiseValue -= 1 - $this->density;

					if($noiseValue > 0){
						$chunk->setBlockId($x, $y, $z, Block::NETHERRACK);
					}elseif($y <= $this->waterHeight){
						$chunk->setBlockId($x, $y, $z, Block::STILL_LAVA);
						$chunk->setBlockLight($x, $y + 1, $z, 15);
					}
				}
			}
		}

		foreach($this->generationPopulators as $populator){
			$populator->populate($this->level, $chunkX, $chunkZ, $this->random);
		}
	}

	public function populateChunk($chunkX, $chunkZ){
		$this->random->setSeed(0xdeadbeef ^ ($chunkX << 8) ^ $chunkZ ^ $this->level->getSeed());
		foreach($this->populators as $populator){
			$populator->populate($this->level, $chunkX, $chunkZ, $this->random);
		}
		$this->decorateBiomes($chunkX, $chunkZ);

		$chunk = $this->level->getChunk($chunkX, $chunkZ);
		$biome = Biome::getBiome($chunk->getBiomeId(7, 7));
		$biome->populateChunk($this->level, $chunkX, $chunkZ, $this->random);
	}

	/**
	 * 下界群系简化分布:低频区域噪声分带(绯红森林/玄武岩三角洲/诡异森林/荒地)。
	 * 装饰方块载体包(绯红/诡异菌岩等真身)未合并,先用现有方块近似并注明:
	 * 绯红菌岩≈红色蘑菇块、菌柄≈棕色蘑菇块、疣块=下界疣块(115 原生);
	 * 诡异菌岩≈青金石块、菌柄≈云杉原木;玄武岩≈圆石柱。
	 * 载体落地后把这里的近似 id 换成载体 (id,meta) 即可。
	 */
	private function decorateBiomes($chunkX, $chunkZ){
		$chunk = $this->level->getChunk($chunkX, $chunkZ);
		if($chunk === null){
			return;
		}
		for($x = 0; $x < 16; ++$x){
			for($z = 0; $z < 16; ++$z){
				$wx = $chunkX * 16 + $x;
				$wz = $chunkZ * 16 + $z;
				$n = $this->noiseBase->noise2D($wx / 96, $wz / 96, true);
				if($n > 0.3){
					$biome = "crimson";
				}elseif($n < -0.3){
					$biome = "warped";
				}elseif($n > 0.05){
					$biome = "basalt";
				}else{
					continue; //下界荒地:保持原样
				}
				//找地表:自上而下第一块下界岩且上方为空气(避开岩浆海面与洞顶)
				$surfaceY = -1;
				for($y = 110; $y > $this->waterHeight; --$y){
					if($chunk->getBlockId($x, $y, $z) === Block::NETHERRACK and $chunk->getBlockId($x, $y + 1, $z) === Block::AIR){
						$surfaceY = $y;
						break;
					}
				}
				if($surfaceY < 0){
					continue;
				}
				$r = $this->random->nextRange(0, 99);
				if($biome === "crimson"){
					$chunk->setBlockId($x, $surfaceY, $z, Block::RED_MUSHROOM_BLOCK);
					if($r < 2){ //巨型菌菇:菌柄+菌盖
						$h = $this->random->nextRange(3, 5);
						for($i = 1; $i <= $h and $surfaceY + $i < 126; ++$i){
							$chunk->setBlockId($x, $surfaceY + $i, $z, Block::BROWN_MUSHROOM_BLOCK);
						}
						if($surfaceY + $h + 1 < 127){
							$chunk->setBlockId($x, $surfaceY + $h + 1, $z, Block::RED_MUSHROOM_BLOCK);
						}
					}elseif($r < 8){
						$chunk->setBlockId($x, $surfaceY + 1, $z, Block::RED_MUSHROOM);
					}elseif($r < 11){
						$chunk->setBlockId($x, $surfaceY, $z, Block::NETHER_WART_BLOCK);
					}
				}elseif($biome === "warped"){
					$chunk->setBlockId($x, $surfaceY, $z, Block::LAPIS_BLOCK);
					if($r < 2){
						$h = $this->random->nextRange(3, 5);
						for($i = 1; $i <= $h and $surfaceY + $i < 126; ++$i){
							$chunk->setBlock($x, $surfaceY + $i, $z, Block::LOG, 1); //云杉原木近似诡异菌柄
						}
						if($surfaceY + $h + 1 < 127){
							$chunk->setBlockId($x, $surfaceY + $h + 1, $z, Block::LAPIS_BLOCK);
						}
					}elseif($r < 6){
						$chunk->setBlockId($x, $surfaceY + 1, $z, Block::BROWN_MUSHROOM);
					}
				}else{ //basalt 玄武岩三角洲
					$chunk->setBlockId($x, $surfaceY, $z, Block::COBBLESTONE);
					if($r < 3){ //玄武岩柱
						$h = $this->random->nextRange(2, 6);
						for($i = 1; $i <= $h and $surfaceY + $i < 126; ++$i){
							$chunk->setBlockId($x, $surfaceY + $i, $z, Block::COBBLESTONE);
						}
					}elseif($r < 10){
						$chunk->setBlockId($x, $surfaceY, $z, Block::GRAVEL);
					}
				}
			}
		}
	}

	public function getSpawn(){
		return new Vector3(127.5, 128, 127.5);
	}

}