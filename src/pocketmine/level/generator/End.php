<?php

namespace pocketmine\level\generator;

use pocketmine\block\Block;
use pocketmine\level\ChunkManager;
use pocketmine\level\generator\biome\Biome;
use pocketmine\math\Vector3;
use pocketmine\utils\Random;

/**
 * 末地生成器:一座主岛(末地石椭球)+ 黑曜石柱环 + 基岩出口传送门
 * + 出生台,不做外岛/末地城。岛心 (0,64,0),半径约 52。
 * 出口传送门在岛心顶部:基岩框 + EndPortal 方块,龙死后在其上生成龙蛋
 * (见 EnderDragon::onDeath)。柱顶坐标供末地水晶生成(EnderDragon::ensureFight)。
 */
class End extends Generator{

	/** 柱子 [x, z, 柱顶y](水晶站在柱顶 y+1) */
	const PILLARS = [
		[42, 0, 76], [34, 25, 79], [13, 40, 82], [-13, 40, 85], [-34, 25, 88],
		[-42, 0, 91], [-34, -25, 88], [-13, -40, 85], [13, -40, 82], [34, -25, 79],
	];

	/** 出口传送门中心 */
	const EXIT_X = 0;
	const EXIT_Y = 69;
	const EXIT_Z = 0;

	/** 出生台中心(玩家进末地落点) */
	const SPAWN_X = 100;
	const SPAWN_Y = 65;
	const SPAWN_Z = 0;

	private $level;
	private $chunk;
	private $random;
	private $options;

	public function getSettings(){
		return [];
	}

	public function getName(){
		return "End";
	}

	public function __construct(array $settings = []){
		$this->options = $settings;
	}

	public function init(ChunkManager $level, Random $random){
		$this->level = $level;
		$this->random = $random;
	}

	public function generateChunk($chunkX, $chunkZ){
		$this->chunk = clone $this->level->getChunk($chunkX, $chunkZ);
		$this->chunk->setGenerated();
		$c = Biome::getBiome(9)->getColor();
		$R = $c >> 16;
		$G = ($c >> 8) & 0xff;
		$B = $c & 0xff;

		for($Z = 0; $Z < 16; ++$Z){
			for($X = 0; $X < 16; ++$X){
				$this->chunk->setBiomeId($X, $Z, 9);
				$this->chunk->setBiomeColor($X, $Z, $R, $G, $B);
				$wx = ($chunkX << 4) + $X;
				$wz = ($chunkZ << 4) + $Z;
				for($y = 0; $y < 128; ++$y){
					$id = Block::AIR;
					//主岛椭球:中心 y=58,纵半径 10,横半径 52
					$dx = $wx / 52.0;
					$dy = ($y - 58) / 10.0;
					$dz = $wz / 52.0;
					if($dx * $dx + $dy * $dy + $dz * $dz <= 1.0){
						$id = Block::END_STONE;
					}
					//出生台:黑曜石 5x5
					if($y === self::SPAWN_Y - 1 and abs($wx - self::SPAWN_X) <= 2 and abs($wz - self::SPAWN_Z) <= 2){
						$id = Block::OBSIDIAN;
					}
					if($id !== Block::AIR){
						$this->chunk->setBlockId($X, $y, $Z, $id);
					}
				}
			}
		}

		//黑曜石柱(半径 2 的圆柱,柱顶放基岩托水晶)
		foreach(self::PILLARS as $pillar){
			[$px, $pz, $top] = $pillar;
			for($dx = -2; $dx <= 2; ++$dx){
				for($dz = -2; $dz <= 2; ++$dz){
					if($dx * $dx + $dz * $dz > 5){
						continue;
					}
					$wx = $px + $dx;
					$wz = $pz + $dz;
					if(($wx >> 4) !== $chunkX or ($wz >> 4) !== $chunkZ){
						continue;
					}
					for($y = 50; $y <= $top; ++$y){
						$this->chunk->setBlockId($wx & 0xf, $y, $wz & 0xf, $y === $top ? Block::BEDROCK : Block::OBSIDIAN);
					}
				}
			}
		}

		//出口传送门:基岩框(3x3 外圈+中心柱)+ EndPortal 3x3
		for($dx = -2; $dx <= 2; ++$dx){
			for($dz = -2; $dz <= 2; ++$dz){
				$wx = self::EXIT_X + $dx;
				$wz = self::EXIT_Z + $dz;
				if(($wx >> 4) !== $chunkX or ($wz >> 4) !== $chunkZ){
					continue;
				}
				if(abs($dx) === 2 or abs($dz) === 2){
					$this->chunk->setBlockId($wx & 0xf, self::EXIT_Y, $wz & 0xf, Block::BEDROCK);
				}else{
					$this->chunk->setBlockId($wx & 0xf, self::EXIT_Y, $wz & 0xf, Block::END_PORTAL);
				}
			}
		}
		if((self::EXIT_X >> 4) === $chunkX and (self::EXIT_Z >> 4) === $chunkZ){
			//中心基岩柱(龙蛋生成在其上)
			for($y = self::EXIT_Y + 1; $y <= self::EXIT_Y + 3; ++$y){
				$this->chunk->setBlockId(self::EXIT_X & 0xf, $y, self::EXIT_Z & 0xf, Block::BEDROCK);
			}
		}

		$chunk = clone $this->chunk;
		$chunk->setX($chunkX);
		$chunk->setZ($chunkZ);
		$this->level->setChunk($chunkX, $chunkZ, $chunk);
	}

	public function populateChunk($chunkX, $chunkZ){

	}

	public function getSpawn(){
		return new Vector3(self::SPAWN_X + 0.5, self::SPAWN_Y, self::SPAWN_Z + 0.5);
	}
}
