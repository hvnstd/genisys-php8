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
namespace pocketmine\inventory;

use pocketmine\block\BlockCarrier;
use pocketmine\block\Planks;
use pocketmine\block\Quartz;
use pocketmine\block\Sandstone;
use pocketmine\block\Slab;
use pocketmine\block\Stone;
use pocketmine\block\StoneBricks;
use pocketmine\block\StoneWall;
use pocketmine\block\Wood;
use pocketmine\block\Wood2;
use pocketmine\item\Item;
use pocketmine\item\Potion;
use pocketmine\utils\UUID;
use pocketmine\Server;
use pocketmine\utils\MainLogger;
use pocketmine\utils\Config;

class CraftingManager{
	/** @var Recipe[] */
	public $recipes = [];

	/** @var Recipe[][] */
	protected $recipeLookup = [];

	/** @var FurnaceRecipe[] */
	public $furnaceRecipes = [];

	/** @var BrewingRecipe[] */
	public $brewingRecipes = [];

	private static $RECIPE_COUNT = 0;

	public function __construct(bool $useJson = false){
		$this->registerBrewingStand();
		if($useJson){
			// load recipes from src/pocketmine/recipes.json
			$recipes = new Config(Server::getInstance()->getFilePath() . "src/pocketmine/resources/recipes.json", Config::JSON, []);

			MainLogger::getLogger()->info("Loading recipes...");
			foreach($recipes->getAll() as $recipe){
				switch($recipe["Type"]){
					case 0:
						// TODO: handle multiple result items
						if(count($recipe["Result"]) == 1){
							$first = $recipe["Result"][0];
							$result = new ShapelessRecipe(Item::get($first["ID"], $first["Damage"], $first["Count"]));

							foreach($recipe["Ingredients"] as $ingredient){
								//Damage -1 = 任意耐久,与 shaped 分支一致转 null
								$result->addIngredient(Item::get($ingredient["ID"], ($ingredient["Damage"] < 0 ? null : $ingredient["Damage"]), $ingredient["Count"]));
							}
							$this->registerRecipe($result);
						}
						break;
					case 1:
						// TODO: handle multiple result items
						if(count($recipe["Result"]) == 1){
							$first = $recipe["Result"][0];
							$result = new ShapedRecipeFromJson(Item::get($first["ID"], $first["Damage"], $first["Count"]), $recipe["Height"], $recipe["Width"]);

							$shape = array_chunk($recipe["Ingredients"], $recipe["Width"]);
							foreach($shape as $y => $row){
								foreach($row as $x => $ingredient){
									$result->addIngredient($x, $y, Item::get($ingredient["ID"], ($ingredient["Damage"] < 0 ? null : $ingredient["Damage"]), $ingredient["Count"]));
								}
							}
							$this->registerRecipe($result);
						}
						break;
					case 2:
						$result = $recipe["Result"];
						$resultItem = Item::get($result["ID"], $result["Damage"], $result["Count"]);
						$this->registerRecipe(new FurnaceRecipe($resultItem, Item::get($recipe["Ingredients"], 0,1)));
						break;
					case 3:
						$result = $recipe["Result"];
						$resultItem = Item::get($result["ID"], $result["Damage"], $result["Count"]);
						$this->registerRecipe(new FurnaceRecipe($resultItem, Item::get($recipe["Ingredients"]["ID"], $recipe["Ingredients"]["Damage"], 1)));
						break;
					default:
						break;
				}
			}
		}else{
			//$this->registerStonecutter();
			$this->registerFurnace();
			$this->registerDyes();
			$this->registerConcretePowder();
			$this->registerDecorWood();
		$this->registerFunctionalBlocks();
			$this->registerIngots();
			$this->registerPotions();
			$this->registerTools();
			$this->registerWeapons();
			$this->registerArmor();
			$this->registerNetherite();
			//末影之眼 = 烈焰粉 + 末影珍珠(canonical 1012/1013)
			$eyeRecipe = new ShapelessRecipe(Item::get(Item::ENDER_EYE, 0, 1));
			$eyeRecipe->addIngredient(Item::get(Item::BLAZE_POWDER, 0, 1));
			$eyeRecipe->addIngredient(Item::get(Item::ENDER_PEARL, 0, 1));
			$this->registerRecipe($eyeRecipe);
			$this->registerStoneDecor();
			$this->registerShulkerFirework();
			$this->registerShieldCrossbow();
			$this->registerRedstone();
			$this->registerMiscContent();
			$this->registerFood();
			$this->registerBrewingStand();
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::CLAY_BLOCK, 0, 1),
				"XX ",
				"XX ",
				"   "
			))->setIngredient("X", Item::get(Item::CLAY, 0, 4)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::WORKBENCH, 0, 1),
				"XX",
				"XX"
			))->setIngredient("X", Item::get(Item::WOODEN_PLANK, null)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::GLOWSTONE_BLOCK, 0, 1),
				"XX",
				"XX"
			))->setIngredient("X", Item::get(Item::GLOWSTONE_DUST, 0, 4)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::LIT_PUMPKIN, 0, 1),
				"X ",
				"Y "
			))->setIngredient("X", Item::get(Item::PUMPKIN, 0, 1))->setIngredient("Y", Item::get(Item::TORCH, 0, 1)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::SNOW_BLOCK, 0, 1),
				"XX",
				"XX"
			))->setIngredient("X", Item::get(Item::SNOWBALL)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::SNOW_LAYER, 0, 6),
				"X"
			))->setIngredient("X", Item::get(Item::SNOW_BLOCK, 0, 3)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::STICK, 0, 4),
				"X ",
				"X "
			))->setIngredient("X", Item::get(Item::WOODEN_PLANK, null)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::STONECUTTER, 0, 1),
				"XX",
				"XX"
			))->setIngredient("X", Item::get(Item::COBBLESTONE)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::WOODEN_PLANK, Planks::OAK, 4),
				"X"
			))->setIngredient("X", Item::get(Item::WOOD, Wood::OAK, 1)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::WOODEN_PLANK, Planks::SPRUCE, 4),
				"X"
			))->setIngredient("X", Item::get(Item::WOOD, Wood::SPRUCE, 1)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::WOODEN_PLANK, Planks::BIRCH, 4),
				"X"
			))->setIngredient("X", Item::get(Item::WOOD, Wood::BIRCH, 1)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::WOODEN_PLANK, Planks::JUNGLE, 4),
				"X"
			))->setIngredient("X", Item::get(Item::WOOD, Wood::JUNGLE, 1)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::WOODEN_PLANK, Planks::ACACIA, 4),
				"X"
			))->setIngredient("X", Item::get(Item::WOOD2, Wood2::ACACIA, 1)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::WOODEN_PLANK, Planks::DARK_OAK, 4),
				"X"
			))->setIngredient("X", Item::get(Item::WOOD2, Wood2::DARK_OAK, 1)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::WOOL, 0, 1),
				"XX",
				"XX"
			))->setIngredient("X", Item::get(Item::STRING, 0, 4)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::TORCH, 0, 4),
				"C ",
				"S"
			))->setIngredient("C", Item::get(Item::COAL, 0, 1))->setIngredient("S", Item::get(Item::STICK, 0, 1)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::TORCH, 0, 4),
				"C ",
				"S"
			))->setIngredient("C", Item::get(Item::COAL, 1, 1))->setIngredient("S", Item::get(Item::STICK, 0, 1)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::SUGAR, 0, 1),
				"S"
			))->setIngredient("S", Item::get(Item::SUGARCANE, 0, 1)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BED, 0, 1),
				"WWW",
				"PPP",
				"   "
			))->setIngredient("W", Item::get(Item::WOOL, null, 3))->setIngredient("P", Item::get(Item::WOODEN_PLANK, null, 3)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::CHEST, 0, 1),
				"PPP",
				"P P",
				"PPP"
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, null, 8)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::ENCHANTMENT_TABLE, 0, 1),
				" B ",
				"DOD",
				"OOO"
			))->setIngredient("D", Item::get(Item::DIAMOND, 0, 2))->setIngredient("O", Item::get(Item::OBSIDIAN, 0, 4))->setIngredient("B", Item::get(Item::BOOK, 0, 1)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FENCE, 0, 3),
				"PSP",
				"PSP",
				"   "
			))->setIngredient("S", Item::get(Item::STICK, 0, 2))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::OAK, 4)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FENCE, Planks::SPRUCE, 3),
				"PSP",
				"PSP",
				"   "
			))->setIngredient("S", Item::get(Item::STICK, 0, 2))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::SPRUCE, 4)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FENCE, Planks::BIRCH, 3),
				"PSP",
				"PSP",
				"   "
			))->setIngredient("S", Item::get(Item::STICK, 0, 2))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::BIRCH, 4)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FENCE, Planks::JUNGLE, 3),
				"PSP",
				"PSP",
				"   "
			))->setIngredient("S", Item::get(Item::STICK, 0, 2))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::JUNGLE, 4)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FENCE, Planks::ACACIA, 3),
				"PSP",
				"PSP",
				"   "
			))->setIngredient("S", Item::get(Item::STICK, 0, 2))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::ACACIA, 4)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FENCE, Planks::DARK_OAK, 3),
				"PSP",
				"PSP",
				"   "
			))->setIngredient("S", Item::get(Item::STICK, 0, 2))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::DARK_OAK, 4)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FENCE_GATE, 0, 1),
				"SPS",
				"SPS",
				"   "
			))->setIngredient("S", Item::get(Item::STICK, 0, 4))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::OAK, 2)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FENCE_GATE_SPRUCE, 0, 1),
				"SPS",
				"SPS",
				"   "
			))->setIngredient("S", Item::get(Item::STICK, 0, 4))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::SPRUCE, 2)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FENCE_GATE_BIRCH, 0, 1),
				"SPS",
				"SPS",
				"   "
			))->setIngredient("S", Item::get(Item::STICK, 0, 4))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::BIRCH, 2)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FENCE_GATE_JUNGLE, 0, 1),
				"SPS",
				"SPS",
				"   "
			))->setIngredient("S", Item::get(Item::STICK, 0, 4))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::JUNGLE, 2)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FENCE_GATE_DARK_OAK, 0, 1),
				"SPS",
				"SPS",
				"   "
			))->setIngredient("S", Item::get(Item::STICK, 0, 4))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::DARK_OAK, 2)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FENCE_GATE_ACACIA, 0, 1),
				"SPS",
				"SPS",
				"   "
			))->setIngredient("S", Item::get(Item::STICK, 0, 4))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::ACACIA, 2)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FURNACE, 0, 1),
				"CCC",
				"C C",
				"CCC"
			))->setIngredient("C", Item::get(Item::COBBLESTONE, 0, 8)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::GLASS_PANE, 0, 16),
				"GGG",
				"GGG",
				"   "
			))->setIngredient("G", Item::get(Item::GLASS, 0, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::LADDER, 0, 2),
				"S S",
				"SSS",
				"S S"
			))->setIngredient("S", Item::get(Item::STICK, 0, 7)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::NETHER_REACTOR, 0, 1),
				"IDI",
				"IDI",
				"IDI"
			))->setIngredient("D", Item::get(Item::DIAMOND, 0, 3))->setIngredient("I", Item::get(Item::IRON_INGOT, 0, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::TRAPDOOR, 0, 2),
				"PPP",
				"PPP",
				"   "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, null, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::WOODEN_DOOR, 0, 3),
				"PP ",
				"PP ",
				"PP "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, null, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BIRCH_DOOR, 0, 3),
				"PP ",
				"PP ",
				"PP "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::BIRCH, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::SPRUCE_DOOR, 0, 3),
				"PP ",
				"PP ",
				"PP "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::SPRUCE, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::JUNGLE_DOOR, 0, 3),
				"PP ",
				"PP ",
				"PP "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::JUNGLE, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::ACACIA_DOOR, 0, 3),
				"PP ",
				"PP ",
				"PP "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::ACACIA, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::DARK_OAK_DOOR, 0, 3),
				"PP ",
				"PP ",
				"PP "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::DARK_OAK, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::IRON_DOOR, 0, 1),
				"II ",
				"II ",
				"II "
			))->setIngredient("I", Item::get(Item::IRON_INGOT, 0, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BOAT, 0, 1),
				"PSP",
				"PPP",
				"   "
			))->setIngredient("S", Item::get(Item::WOODEN_SHOVEL, 0, 1))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::OAK, 5)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BOAT, 1, 1),
				"PSP",
				"PPP",
				"   "
			))->setIngredient("S", Item::get(Item::WOODEN_SHOVEL, 0, 1))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::SPRUCE, 5))); 
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BOAT, 2, 1),
				"PSP",
				"PPP",
				"   "
			))->setIngredient("S", Item::get(Item::WOODEN_SHOVEL, 0, 1))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::BIRCH, 5))); 
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BOAT, 3, 1),
				"PSP",
				"PPP",
				"   "
			))->setIngredient("S", Item::get(Item::WOODEN_SHOVEL, 0, 1))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::JUNGLE, 5)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BOAT, 4, 1),
				"PSP",
				"PPP",
				"   "
			))->setIngredient("S", Item::get(Item::WOODEN_SHOVEL, 0, 1))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::ACACIA, 5)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BOAT, 5, 1),
				"PSP",
				"PPP",
				"   "
			))->setIngredient("S", Item::get(Item::WOODEN_SHOVEL, 0, 1))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::DARK_OAK, 5)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::WOODEN_STAIRS, 0, 4),
				"  P",
				" PP",
				"PPP"
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::OAK, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::WOOD_SLAB, Planks::OAK, 6),
				"PPP",
				"   ",
				"   "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::OAK, 3)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::SPRUCE_WOOD_STAIRS, 0, 4),
				"  P",
				" PP",
				"PPP"
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::SPRUCE, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::WOOD_SLAB, Planks::SPRUCE, 6),
				"PPP",
				"   ",
				"   "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::SPRUCE, 3)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BIRCH_WOOD_STAIRS, 0, 4),
				"  P",
				" PP",
				"PPP"
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::BIRCH, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::WOOD_SLAB, Planks::BIRCH, 6),
				"PPP",
				"   ",
				"   "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::BIRCH, 3)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::JUNGLE_WOOD_STAIRS, 0, 4),
				"P",
				"PP",
				"PPP"
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::JUNGLE, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::WOOD_SLAB, Planks::JUNGLE, 6),
				"PPP",
				"   ",
				"   "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::JUNGLE, 3)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::ACACIA_WOOD_STAIRS, 0, 4),
				"  P",
				" PP",
				"PPP"
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::ACACIA, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::WOOD_SLAB, Planks::ACACIA, 6),
				"PPP",
				"   ",
				"   "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::ACACIA, 3)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::DARK_OAK_WOOD_STAIRS, 0, 4),
				"  P",
				" PP",
				"PPP"
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::DARK_OAK, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::WOOD_SLAB, Planks::DARK_OAK, 6),
				"PPP",
				"   ",
				"   "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, Planks::DARK_OAK, 3)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BUCKET, 0, 1),
				"I I",
				" I ",
				"   "
			))->setIngredient("I", Item::get(Item::IRON_INGOT, 0, 3)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::CLOCK, 0, 1),
				" G ",
				"GRG",
				" G "
			))->setIngredient("G", Item::get(Item::GOLD_INGOT, 0, 4))->setIngredient("R", Item::get(Item::REDSTONE_DUST, 0, 1)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::COMPASS, 0, 1),
				" I ",
				"IRI",
				" I"
			))->setIngredient("I", Item::get(Item::IRON_INGOT, 0, 4))->setIngredient("R", Item::get(Item::REDSTONE_DUST, 0, 1)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::TNT, 0, 1),
				"GSG",
				"SGS",
				"GSG"
			))->setIngredient("G", Item::get(Item::GUNPOWDER, 0, 5))->setIngredient("S", Item::get(Item::SAND, null, 4)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BOWL, 0, 4),
				"P P",
				" P ",
				"   "
			))->setIngredient("P", Item::get(Item::WOODEN_PLANKS, null, 3)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::MINECART, 0, 1),
				"I I",
				"III"
			))->setIngredient("I", Item::get(Item::IRON_INGOT, 0, 5)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BOOK, 0, 1),
				"   ",
				"PP ",
				"P  "
			))->setIngredient("P", Item::get(Item::PAPER, 0, 3)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BOOKSHELF, 0, 1),
				"PPP",
				"BBB",
				"PPP"
			))->setIngredient("P", Item::get(Item::WOODEN_PLANK, null, 6))->setIngredient("B", Item::get(Item::BOOK, 0, 3)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::PAINTING, 0, 1),
				"SSS",
				"SWS",
				"SSS"
			))->setIngredient("S", Item::get(Item::STICK, 0, 8))->setIngredient("W", Item::get(Item::WOOL, null, 1)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::PAPER, 0, 3),
				"   ",
				"SSS",
				"   "
			))->setIngredient("S", Item::get(Item::SUGARCANE, 0, 3)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::SIGN, 0, 3),
				"PPP",
				"PPP",
				" S"
			))->setIngredient("S", Item::get(Item::STICK, 0, 1))->setIngredient("P", Item::get(Item::WOODEN_PLANKS, null, 6))); //TODO: check if it gives one sign or three
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::IRON_BARS, 0, 16),
				"III",
				"III",
				"   "
			))->setIngredient("I", Item::get(Item::IRON_INGOT, 0, 6)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::GLASS_BOTTLE, 0, 3),
				"G G",
				" G ",
				"   "
			))->setIngredient("G", Item::get(Item::GLASS, 0, 3)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::WOODEN_PRESSURE_PLATE, 0, 1),
				"   ",
				"   ",
				"XX "
			))->setIngredient("X", Item::get(Item::WOODEN_PLANK, null, 2)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::HEAVY_WEIGHTED_PRESSURE_PLATE, 0, 1),
				"   ",
				"XX ",
				"   "
			))->setIngredient("X", Item::get(Item::IRON_INGOT, 0, 2)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::LIGHT_WEIGHTED_PRESSURE_PLATE, 0, 1),
				"   ",
				"XX ",
				"   "
			))->setIngredient("X", Item::get(Item::GOLD_INGOT, 0, 2)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::STONE_PRESSURE_PLATE, 0, 1),
				"   ",
				"XX ",
				"   "
			))->setIngredient("X", Item::get(Item::STONE, 0, 2)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::INACTIVE_REDSTONE_LAMP, 0, 1),
				" R ",
				"RGR",
				" R "
			))->setIngredient("R", Item::get(Item::REDSTONE, 0, 4))->setIngredient("G", Item::get(Item::GLOWSTONE_BLOCK, 0, 1)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::REDSTONE_TORCH, 0, 1),
				"   ",
				" R ",
				" S "
			))->setIngredient("R", Item::get(Item::REDSTONE, 0, 1))->setIngredient("S", Item::get(Item::STICK, 0, 1)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::WOODEN_BUTTON, 0, 1),
				"   ",
				" X ",
				"   "
			))->setIngredient("X", Item::get(Item::WOODEN_PLANK, null, 1)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::STONE_BUTTON, 0, 1),
				"   ",
				" X ",
				"   "
			))->setIngredient("X", Item::get(Item::COBBLESTONE, 0, 1)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::LEVER, 0, 1),
				"   ",
				" X ",
				" Y "
			))->setIngredient("X", Item::get(Item::STICK, 0, 1))->setIngredient("Y", Item::get(Item::COBBLESTONE, 0, 1)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::COBBLESTONE_STAIRS, 0, 4),
				"P  ",
				"PP ",
				"PPP"
			))->setIngredient("P", Item::get(Item::COBBLESTONE, 0, 6)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::STONE_BRICK_STAIRS, 0, 4),
				"P  ",
				"PP ",
				"PPP"
			))->setIngredient("P", Item::get(Item::STONE_BRICK, 0, 6)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::SLAB, 0, 6),
				"   ",
				"PPP",
				"   "
			))->setIngredient("P", Item::get(Item::STONE, '', 3)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::SLAB, 5, 6),
				"   ",
				"PPP",
				"   "
			))->setIngredient("P", Item::get(Item::STONE_BRICK, '', 3)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::STONE_BRICK, 3, 1),
				"   ",
				"PP "
			))->setIngredient("P", Item::get(Item::SLAB, 5, 2)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::SLAB, 1, 6),
				"PPP",
				"   ",
				"   "
			))->setIngredient("P", Item::get(Item::SANDSTONE, null, 3)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::RED_SANDSTONE_SLAB, 0, 6),
				"PPP",
				"   ",
				"   "
			))->setIngredient("P", Item::get(Item::RED_SANDSTONE, null, 3)));

			$this->registerRecipe((new ShapedRecipe(Item::get(Item::SANDSTONE, 1, 1),
				"P ",
				"P "
			))->setIngredient("P", Item::get(Item::SLAB, 1, 2)));

			$this->registerRecipe((new ShapedRecipe(Item::get(Item::RED_SANDSTONE, 1, 1),
				"P ",
				"P "
			))->setIngredient("P", Item::get(Item::RED_SANDSTONE_SLAB, 0, 2)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::STONE_BRICK, 0, 4),
				"XX ",
				"XX "
			))->setIngredient("X", Item::get(Item::STONE, '', 4)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::QUARTZ_BLOCK, 0, 1),
				"XX ",
				"XX ",
				"   "
			))->setIngredient("X", Item::get(Item::QUARTZ, 0, 4)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BRICK_STAIRS, 0, 4),
				"P  ",
				"PP ",
				"PPP"
			))->setIngredient("P", Item::get(Item::BRICKS_BLOCK, 0, 6)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BRICKS_BLOCK, 0, 1),
				"XX ",
				"XX "
			))->setIngredient("X", Item::get(Item::BRICK, 0, 4)));
			
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FLOWER_POT, 0, 1),
				"X X",
				" X ",
				"   "
			))->setIngredient("X", Item::get(Item::BRICK, 0, 3)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::SLAB, 4, 6),
				"   ",
				"PPP",
				"   "
			))->setIngredient("P", Item::get(Item::BRICKS_BLOCK, 0, 3)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::QUARTZ_BLOCK, 1, 1),
				"   ",
				"PP "
			))->setIngredient("P", Item::get(Item::SLAB, 6, 2)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::SLAB, 3, 6),
				"   ",
				"PPP",
				"   "
			))->setIngredient("P", Item::get(Item::COBBLESTONE, 0, 3)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::COBBLESTONE, 0, 1),
				"   ",
				"PP "
			))->setIngredient("P", Item::get(Item::SLAB, 3, 2)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::COBBLESTONE_WALL, 0, 6),
				"PPP",
				"PPP",
				"   "
			))->setIngredient("P", Item::get(Item::COBBLESTONE, 0, 6)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::COBBLESTONE_WALL, 1, 6),
				"PPP",
				"PPP",
				"   "
			))->setIngredient("P", Item::get(Item::MOSS_STONE, 0, 6)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::NETHER_BRICKS, 0, 1),
				"XX ",
				"XX "
			))->setIngredient("X", Item::get(Item::NETHER_BRICK, 0, 4)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::NETHER_BRICKS_STAIRS, 0, 4),
				"XXX",
				"XXX"
			))->setIngredient("X", Item::get(Item::NETHER_BRICKS, 0, 6)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::QUARTZ_BLOCK, 2, 2),
				"P  ",
				"P  ",
				"   "
			))->setIngredient("P", Item::get(Item::QUARTZ_BLOCK, 0, 2)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::SLAB, 6, 6),
				"   ",
				"PPP",
				"   "
			))->setIngredient("P", Item::get(Item::QUARTZ_BLOCK, 0, 3)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::SANDSTONE_STAIRS, 0, 4),
				"P  ",
				"PP ",
				"PPP"
			))->setIngredient("P", Item::get(Item::SANDSTONE, 0, 6)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::RED_SANDSTONE_STAIRS, 0, 4),
				"P  ",
				"PP ",
				"PPP"
			))->setIngredient("P", Item::get(Item::RED_SANDSTONE, 0, 6)));

			$this->registerRecipe((new ShapedRecipe(Item::get(Item::SANDSTONE, 0, 1),
				"XX",
				"XX"
			))->setIngredient("X", Item::get(Item::SAND, 0, 4)));

			$this->registerRecipe((new ShapedRecipe(Item::get(Item::RED_SANDSTONE, 0, 1),
				"XX",
				"XX"
			))->setIngredient("X", Item::get(Item::SAND, 1, 4)));

			$this->registerRecipe((new ShapedRecipe(Item::get(Item::SANDSTONE, 2, 4),
				"XX",
				"XX"
			))->setIngredient("X", Item::get(Item::SANDSTONE, 0, 4)));

			$this->registerRecipe((new ShapedRecipe(Item::get(Item::RED_SANDSTONE, 2, 4),
				"XX",
				"XX"
			))->setIngredient("X", Item::get(Item::RED_SANDSTONE, 0, 4)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::STONE, Stone::POLISHED_GRANITE, 4),
				"XX ",
				"XX "
			))->setIngredient("X", Item::get(Item::STONE, Stone::GRANITE, 4)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::STONE, Stone::POLISHED_DIORITE, 4),
				"XX ",
				"XX "
			))->setIngredient("X", Item::get(Item::STONE, Stone::DIORITE, 4)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::STONE, Stone::POLISHED_ANDESITE, 4),
				"XX ",
				"XX "
			))->setIngredient("X", Item::get(Item::STONE, Stone::ANDESITE, 4)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::STONE_BRICK, 1, 1),
				"   ",
				" Y ",
				" X "
			))->setIngredient("X", Item::get(Item::STONE_BRICK, 0, 1))->setIngredient("Y", Item::get(Item::VINES, 0, 1)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::STONE, Stone::GRANITE, 1),
				"   ",
				" Y ",
				" X "
			))->setIngredient("X", Item::get(Item::STONE, Stone::DIORITE, 1))->setIngredient("Y", Item::get(Item::QUARTZ, 0, 1)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::STONE, Stone::DIORITE, 2),
				"YY ",
				"XX ",
				"   "
			))->setIngredient("X", Item::get(Item::COBBLESTONE, 0, 2))->setIngredient("Y", Item::get(Item::QUARTZ, 0, 2)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::STONE, Stone::ANDESITE, 2),
				"   ",
				" Y ",
				" X "
			))->setIngredient("X", Item::get(Item::COBBLESTONE, 0, 1))->setIngredient("Y", Item::get(Item::STONE, Stone::DIORITE, 1)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::FLOWER_POT, 0, 1),
				"B B",
				" B ",
				"   "
			))->setIngredient("B", Item::get(Item::BRICK, null, 1)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::NOTEBLOCK, 0, 1),
				"PPP",
				"PRP",
				"PPP"
			))->setIngredient("P", Item::get(Item::PLANK, null, 1))->setIngredient("R", Item::get(Item::REDSTONE, null, 1)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::ITEM_FRAME, 0, 1),
				"SSS",
				"SLS",
				"SSS"
			))->setIngredient("S", Item::get(Item::STICK, null, 1))->setIngredient("L", Item::get(Item::LEATHER, null, 1)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::CAULDRON, 0, 1),
				"I I",
				"I I",
				"III"
			))->setIngredient("I", Item::get(Item::IRON_INGOT, null, 1)));

			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::ANVIL, 0 ,1),
				"III",
				" G ",
				"GGG"
			))->setIngredient("I", Item::get(Item::IRON_BLOCK, 0, 1))->setIngredient("G", Item::get(Item::IRON_INGOT, null, 1)));
		}
	}

	protected function registerBrewingStand(){
		/*$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::AWKWARD, 1), Item::get(Item::NETHER_WART, 0, 1), Item::get(Item::POTION, Potion::WATER_BOTTLE, 1))); //Akward
		// Potion
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::SPEED, 1), Item::get(Item::SUGAR, 0, 1), Item::get(Item::POTION, Potion::AWKWARD, 1))); //Swiftness
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::SPEED_T, 1), Item::get(Item::REDSTONE, 0, 1), Item::get(Item::POTION, Potion::SPEED, 1))); //Swiftness Extended
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::SPEED_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::SPEED, 1))); //Swiftness II
*/
		//Potion
		//WATER_BOTTLE
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::AWKWARD, 1), Item::get(Item::NETHER_WART, 0, 1), Item::get(Item::POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::THICK, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::MUNDANE_EXTENDED, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::WEAKNESS, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::WATER_BOTTLE, 1)));

		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::MUNDANE, 1), Item::get(Item::GHAST_TEAR, 0, 1), Item::get(Item::POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::MUNDANE, 1), Item::get(Item::GLISTERING_MELON, 0, 1), Item::get(Item::POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::MUNDANE, 1), Item::get(Item::BLAZE_POWDER, 0, 1), Item::get(Item::POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::MUNDANE, 1), Item::get(Item::MAGMA_CREAM, 0, 1), Item::get(Item::POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::MUNDANE, 1), Item::get(Item::SUGAR, 0, 1), Item::get(Item::POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::MUNDANE, 1), Item::get(Item::SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::MUNDANE, 1), Item::get(Item::RABBIT_FOOT, 0, 1), Item::get(Item::POTION, Potion::WATER_BOTTLE, 1)));
		//To WEAKNESS
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::WEAKNESS, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::MUNDANE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::WEAKNESS, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::THICK, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::WEAKNESS_T, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::MUNDANE_EXTENDED, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::WEAKNESS_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::WEAKNESS, 1)));
		//GHAST_TEAR and BLAZE_POWDER
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::REGENERATION, 1), Item::get(Item::GHAST_TEAR, 0, 1), Item::get(Item::POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::REGENERATION_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::REGENERATION, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::REGENERATION_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::REGENERATION, 1)));

		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::STRENGTH, 1), Item::get(Item::BLAZE_POWDER, 0, 1), Item::get(Item::POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::STRENGTH_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::STRENGTH, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::STRENGTH_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::STRENGTH, 1)));
		//SPIDER_EYE GLISTERING_MELON and PUFFERFISH
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::POISON, 1), Item::get(Item::SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::POISON_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::POISON, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::POISON_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::POISON, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::HEALING, 1), Item::get(Item::GLISTERING_MELON, 0, 1), Item::get(Item::POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::HEALING_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::HEALING, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::WATER_BREATHING, 1), Item::get(Item::PUFFER_FISH, 0, 1), Item::get(Item::POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::WATER_BREATHING_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::WATER_BREATHING, 1)));

		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::HARMING, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::WATER_BREATHING, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::HARMING, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::HEALING, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::HARMING, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::POISON, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::HARMING_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::HARMING, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::HARMING_TWO, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::HEALING_TWO, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::HARMING_TWO, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::POISON_T, 1)));
		//SUGAR MAGMA_CREAM and RABBIT_FOOT
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::SPEED, 1), Item::get(Item::SUGAR, 0, 1), Item::get(Item::POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::SPEED_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::SPEED, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::SPEED_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::SPEED, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::FIRE_RESISTANCE, 1), Item::get(Item::MAGMA_CREAM, 0, 1), Item::get(Item::POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::FIRE_RESISTANCE_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::FIRE_RESISTANCE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::LEAPING, 1), Item::get(Item::RABBIT_FOOT, 0, 1), Item::get(Item::POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::LEAPING_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::LEAPING, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::LEAPING_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::LEAPING, 1)));

		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::SLOWNESS, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::FIRE_RESISTANCE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::SLOWNESS, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::SPEED, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::SLOWNESS, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::LEAPING, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::SLOWNESS_T, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::FIRE_RESISTANCE_T, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::SLOWNESS_T, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::LEAPING_T, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::SLOWNESS_T, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::SPEED_T, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::SLOWNESS_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::SLOWNESS, 1)));
		//GOLDEN_CARROT
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::NIGHT_VISION, 1), Item::get(Item::GOLDEN_CARROT, 0, 1), Item::get(Item::POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::NIGHT_VISION_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::NIGHT_VISION, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::INVISIBILITY, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::NIGHT_VISION, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::INVISIBILITY_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::POTION, Potion::INVISIBILITY, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::POTION, Potion::INVISIBILITY_T, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::POTION, Potion::NIGHT_VISION_T, 1)));
		//===================================================================分隔符=======================================================================
		//SPLASH_POTION
		//WATER_BOTTLE
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::AWKWARD, 1), Item::get(Item::NETHER_WART, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::THICK, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::MUNDANE_EXTENDED, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::WEAKNESS, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WATER_BOTTLE, 1)));

		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::MUNDANE, 1), Item::get(Item::GHAST_TEAR, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::MUNDANE, 1), Item::get(Item::GLISTERING_MELON, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::MUNDANE, 1), Item::get(Item::BLAZE_POWDER, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::MUNDANE, 1), Item::get(Item::MAGMA_CREAM, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::MUNDANE, 1), Item::get(Item::SUGAR, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::MUNDANE, 1), Item::get(Item::SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WATER_BOTTLE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::MUNDANE, 1), Item::get(Item::RABBIT_FOOT, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WATER_BOTTLE, 1)));
		//To WEAKNESS
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::WEAKNESS, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::MUNDANE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::WEAKNESS, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::THICK, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::WEAKNESS_T, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::MUNDANE_EXTENDED, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::WEAKNESS_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WEAKNESS, 1)));
		//GHAST_TEAR and BLAZE_POWDER
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::REGENERATION, 1), Item::get(Item::GHAST_TEAR, 0, 1), Item::get(Item::SPLASH_POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::REGENERATION_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::REGENERATION, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::REGENERATION_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::REGENERATION, 1)));

		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::STRENGTH, 1), Item::get(Item::BLAZE_POWDER, 0, 1), Item::get(Item::SPLASH_POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::STRENGTH_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::STRENGTH, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::STRENGTH_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::STRENGTH, 1)));
		//SPIDER_EYE GLISTERING_MELON and PUFFERFISH
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::POISON, 1), Item::get(Item::SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::POISON_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::POISON, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::POISON_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::POISON, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::HEALING, 1), Item::get(Item::GLISTERING_MELON, 0, 1), Item::get(Item::SPLASH_POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::HEALING_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::HEALING, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::WATER_BREATHING, 1), Item::get(Item::PUFFER_FISH, 0, 1), Item::get(Item::SPLASH_POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::WATER_BREATHING_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WATER_BREATHING, 1)));

		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::HARMING, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::WATER_BREATHING, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::HARMING, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::HEALING, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::HARMING, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::POISON, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::HARMING_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::HARMING, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::HARMING_TWO, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::HEALING_TWO, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::HARMING_TWO, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::POISON_T, 1)));
		//SUGAR MAGMA_CREAM and RABBIT_FOOT
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::SPEED, 1), Item::get(Item::SUGAR, 0, 1), Item::get(Item::SPLASH_POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::SPEED_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::SPEED, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::SPEED_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::SPEED, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::FIRE_RESISTANCE, 1), Item::get(Item::MAGMA_CREAM, 0, 1), Item::get(Item::SPLASH_POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::FIRE_RESISTANCE_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::FIRE_RESISTANCE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::LEAPING, 1), Item::get(Item::RABBIT_FOOT, 0, 1), Item::get(Item::SPLASH_POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::LEAPING_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::LEAPING, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::LEAPING_TWO, 1), Item::get(Item::GLOWSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::LEAPING, 1)));

		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::SLOWNESS, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::FIRE_RESISTANCE, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::SLOWNESS, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::SPEED, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::SLOWNESS, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::LEAPING, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::SLOWNESS_T, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::FIRE_RESISTANCE_T, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::SLOWNESS_T, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::LEAPING_T, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::SLOWNESS_T, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::SPEED_T, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::SLOWNESS_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::SLOWNESS, 1)));
		//GOLDEN_CARROT
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::NIGHT_VISION, 1), Item::get(Item::GOLDEN_CARROT, 0, 1), Item::get(Item::SPLASH_POTION, Potion::AWKWARD, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::NIGHT_VISION_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::NIGHT_VISION, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::INVISIBILITY, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::NIGHT_VISION, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::INVISIBILITY_T, 1), Item::get(Item::REDSTONE_DUST, 0, 1), Item::get(Item::SPLASH_POTION, Potion::INVISIBILITY, 1)));
		$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, Potion::INVISIBILITY_T, 1), Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1), Item::get(Item::SPLASH_POTION, Potion::NIGHT_VISION_T, 1)));
		//===================================================================分隔符=======================================================================
		//普通药水升级成喷溅
		foreach (Potion::$POTION_LIST as $temPotion){
			$this->registerBrewingRecipe(new BrewingRecipe(Item::get(Item::SPLASH_POTION, $temPotion, 1), Item::get(Item::GUNPOWDER, 0, 1), Item::get(Item::POTION, $temPotion, 1)));
		}
	}

	protected function registerFurnace(){
		//TODO 修复unll机制   Fix a bug that "NULL" do not working properly
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::STONE, 0, 1), Item::get(Item::COBBLESTONE, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::STONE_BRICK, 2, 1), Item::get(Item::STONE_BRICK, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::GLASS, 0, 1), Item::get(Item::SAND, null, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::GLASS, 0, 1), Item::get(Item::SAND, 1, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::COAL, 1, 1), Item::get(Item::TRUNK, null, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::COAL, 1, 1), Item::get(Item::TRUNK2, null, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::GOLD_INGOT, 0, 1), Item::get(Item::GOLD_ORE, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::IRON_INGOT, 0, 1), Item::get(Item::IRON_ORE, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::EMERALD, 0, 1), Item::get(Item::EMERALD_ORE, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::DIAMOND, 0, 1), Item::get(Item::DIAMOND_ORE, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::NETHER_BRICK, 0, 1), Item::get(Item::NETHERRACK, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::COOKED_PORKCHOP, 0, 1), Item::get(Item::RAW_PORKCHOP, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::BRICK, 0, 1), Item::get(Item::CLAY, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::COOKED_FISH, 0, 1), Item::get(Item::RAW_FISH, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::COOKED_FISH, 1, 1), Item::get(Item::RAW_FISH, 1, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::DYE, 2, 1), Item::get(Item::CACTUS, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::DYE, 1, 1), Item::get(Item::RED_MUSHROOM, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::STEAK, 0, 1), Item::get(Item::RAW_BEEF, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::COOKED_CHICKEN, 0, 1), Item::get(Item::RAW_CHICKEN, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::BAKED_POTATO, 0, 1), Item::get(Item::POTATO, 0, 1)));
		$this->registerRecipe(new FurnaceRecipe(Item::get(Item::HARDENED_CLAY, 0, 1), Item::get(Item::CLAY_BLOCK, 0, 1)));
	}

	protected function registerStonecutter(){
		$shapes = [
			"slab" => [
				"   ",
				"XXX",
				"   "
			],
			"stairs" => [
				"X  ",
				"XX ",
				"XXX"
			],
			"wall/fence" => [
				"XXX",
				"XXX",
				"   "
			],
			"blockrecipe1" => [
				"XX",
				"XX"
			],
			"blockrecipe2X1" => [
				"   ",
				" X ",
				" X "
			],
			"blockrecipe2X2" => [
				"AB",
				"BA"
			],
			"blockrecipe1X2" => [
				"  ",
				"AB"
			]
		];
		$buildRecipes = [];
		// Single ingedient stone cutter recipes:                
		$RESULT_ITEMID = 0;
		$RESULT_META = 1;
		$INGREDIENT_ITEMID = 2;
		$INGREDIENT_META = 3;
		$RECIPE_SHAPE = 4;
		$RESULT_AMOUNT = 5;
		$recipes = [
			//RESULT_ITEM_ID            RESULT_META                 INGREDIENT_ITEMID           INGREDIENT_META     RECIPE_SHAPE        RESULT_AMOUNT
			[Item::SLAB, Slab::STONE, Item::STONE, Stone::NORMAL, "slab", 6],
			[Item::SLAB, Slab::COBBLESTONE, Item::COBBLESTONE, 0, "slab", 6],
			[Item::SLAB, Slab::SANDSTONE, Item::SANDSTONE, 0, "slab", 6],
			[Item::SLAB, Slab::BRICK, Item::BRICK, 0, "slab", 6],
			[Item::SLAB, Slab::STONE_BRICK, Item::STONE_BRICK, StoneBricks::NORMAL, "slab", 6],
			[Item::SLAB, Slab::NETHER_BRICK, Item::NETHER_BRICK_BLOCK, 0, "slab", 6],
			[Item::SLAB, Slab::QUARTZ, Item::QUARTZ_BLOCK, 0, "slab", 6],
			[Item::COBBLESTONE_STAIRS, 0, Item::COBBLESTONE, 0, "stairs", 4],
			[Item::SANDSTONE_STAIRS, 0, Item::SANDSTONE, 0, "stairs", 4],
			[Item::STONE_BRICK_STAIRS, 0, Item::STONE_BRICK, StoneBricks::NORMAL, "stairs", 4],
			[Item::BRICK_STAIRS, 0, Item::BRICKS_BLOCK, 0, "stairs", 4],
			[Item::NETHER_BRICKS_STAIRS, 0, Item::NETHER_BRICK_BLOCK, 0, "stairs", 4],
			[Item::COBBLESTONE_WALL, StoneWall::NONE_MOSSY_WALL, Item::COBBLESTONE, 0, "wall/fence", 6],
			[Item::COBBLESTONE_WALL, StoneWall::MOSSY_WALL, Item::MOSSY_STONE, 0, "wall/fence", 6],
			[Item::NETHER_BRICK_FENCE, 0, Item::NETHER_BRICK_BLOCK, 0, "wall/fence", 6],
			[Item::NETHER_BRICKS, 0, Item::NETHER_BRICK, 0, "blockrecipe1", 1],
			[Item::SANDSTONE, Sandstone::NORMAL, Item::SAND, 0, "blockrecipe1", 1],
			[Item::SANDSTONE, Sandstone::CHISELED, Item::SANDSTONE, Sandstone::NORMAL, "blockrecipe1", 4],
			[Item::STONE_BRICK, StoneBricks::NORMAL, Item::STONE, Stone::NORMAL, "blockrecipe1", 4],
			[Item::STONE_BRICK, StoneBricks::NORMAL, Item::STONE, Stone::POLISHED_GRANITE, "blockrecipe1", 4],
			[Item::STONE_BRICK, StoneBricks::NORMAL, Item::STONE, Stone::POLISHED_DIORITE, "blockrecipe1", 4],
			[Item::STONE_BRICK, StoneBricks::NORMAL, Item::STONE, Stone::POLISHED_ANDESITE, "blockrecipe1", 4],
			[Item::STONE, Stone::POLISHED_GRANITE, Item::STONE, Stone::GRANITE, "blockrecipe1", 4],
			[Item::STONE, Stone::POLISHED_DIORITE, Item::STONE, Stone::DIORITE, "blockrecipe1", 4],
			[Item::STONE, Stone::POLISHED_ANDESITE, Item::STONE, Stone::ANDESITE, "blockrecipe1", 4],
			[Item::QUARTZ_BLOCK, Quartz::QUARTZ_NORMAL, Item::QUARTZ, Stone::ANDESITE, "blockrecipe1", 4],
			[Item::QUARTZ_BLOCK, Quartz::QUARTZ_CHISELED, Item::SLAB, Slab::QUARTZ, "blockrecipe2X1", 1],
			[Item::SANDSTONE, Sandstone::CHISELED, Item::SLAB, Slab::SANDSTONE, "blockrecipe2X1", 1],
			[Item::STONE_BRICK, StoneBricks::CHISELED, Item::SLAB, Slab::STONE_BRICK, "blockrecipe2X1", 1],
		];
		foreach($recipes as $recipe){
			$buildRecipes[] = $this->createOneIngedientRecipe($shapes[$recipe[$RECIPE_SHAPE]], $recipe[$RESULT_ITEMID], $recipe[$RESULT_META], $recipe[$RESULT_AMOUNT], $recipe[$INGREDIENT_ITEMID], $recipe[$INGREDIENT_META], "X", "Stonecutter");
		}
		// Multi-ingredient stone recipes:
		$buildRecipes[] = ((new StonecutterShapedRecipe(Item::get(Item::STONE, Stone::GRANITE, 1),
			...$shapes["blockrecipe1X2"]
		))->setIngredient("A", Item::get(Item::STONE, Stone::DIORITE, 1))->setIngredient("B", Item::get(Item::QUARTZ, Quartz::QUARTZ_NORMAL, 1)));
		$buildRecipes[] = ((new StonecutterShapedRecipe(Item::get(Item::STONE, Stone::DIORITE, 2),
			...$shapes["blockrecipe2X2"]
		))->setIngredient("A", Item::get(Item::COBBLESTONE, 0, 2))->setIngredient("B", Item::get(Item::QUARTZ, 0, 2)));
		$buildRecipes[] = ((new StonecutterShapedRecipe(Item::get(Item::STONE, Stone::ANDESITE, 2),
			...$shapes["blockrecipe1X2"]
		))->setIngredient("A", Item::get(Item::COBBLESTONE, 0, 1))->setIngredient("B", Item::get(Item::STONE, Stone::DIORITE, 1)));
		$buildRecipes[] = ((new StonecutterShapedRecipe(Item::get(Item::STONE_BRICK, StoneBricks::MOSSY, 1),
			...$shapes["blockrecipe1X2"]
		))->setIngredient("A", Item::get(Item::STONE_BRICK, StoneBricks::NORMAL, 1))->setIngredient("B", Item::get(Item::VINES, 0, 1)));
		$this->sortAndAddRecipesArray($buildRecipes);
	}

	private function sortAndAddRecipesArray(&$recipes){
		// Sort the recipes based on the result item name with the bubblesort algoritm.
		for($i = 0; $i < count($recipes); ++$i){
			$current = $recipes[$i];
			$result = $current->getResult();
			for($j = count($recipes) - 1; $j > $i; --$j){
				if($this->sort($result, $recipes[$j]->getResult()) > 0){
					$swap = $current;
					$current = $recipes[$j];
					$recipes[$j] = $swap;
					$result = $current->getResult();
				}
			}
			$this->registerRecipe($current);
		}
	}

	private function createOneIngedientRecipe($recipeshape, $resultitem, $resultitemmeta, $resultitemamound, $ingedienttype, $ingredientmeta, $ingredientname, $inventoryType = ""){
		$ingredientamount = 0;
		$height = 0;
		// count how many of the ingredient are in the recipe and check height for big or small recipe.
		foreach($recipeshape as $line){
			$height += 1;
			$width = strlen($line);
			$ingredientamount += substr_count($line, $ingredientname);
		}
		$recipe = null;
		if($height < 3){
			// Process small recipe
			$fullClassName = "pocketmine\\inventory\\" . $inventoryType . "ShapedRecipe";// $ShapeClass."ShapedRecipe";
			$recipe = ((new $fullClassName(Item::get($resultitem, $resultitemmeta, $resultitemamound),
				...$recipeshape
			))->setIngredient($ingredientname, Item::get($ingedienttype, $ingredientmeta, $ingredientamount)));
		}else{
			// Process big recipe
			$fullClassName = "pocketmine\\inventory\\" . $inventoryType . "BigShapedRecipe";
			$recipe = ((new $fullClassName(Item::get($resultitem, $resultitemmeta, $resultitemamound),
				...$recipeshape
			))->setIngredient($ingredientname, Item::get($ingedienttype, $ingredientmeta, $ingredientamount)));
		}
		return $recipe;
	}

	protected function registerFood(){
		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::MELON_BLOCK, 0, 1),
			"XXX",
			"XXX",
			"XXX"
		))->setIngredient("X", Item::get(Item::MELON_SLICE, 0, 9)));

		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BEETROOT_SOUP, 0, 1),
			"XXX",
			"XXX",
			" Y "
		))->setIngredient("X", Item::get(Item::BEETROOT, 0, 6))->setIngredient("Y", Item::get(Item::BOWL, 0, 1)));


		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BREAD, 0, 1),
			"   ",
			"   ",
			"XXX"
		))->setIngredient("X", Item::get(Item::WHEAT, 0, 3)));

		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::CAKE, 0, 1),
			"XXX",
			"YZY",
			"AAA"
		))->setIngredient("X", Item::get(Item::BUCKET, 1, 3))->setIngredient("Y", Item::get(Item::SUGAR, 0, 2))->setIngredient("Z", Item::get(Item::EGG, 0, 1))->setIngredient("A", Item::get(Item::WHEAT, 0, 3)));

		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::COOKIE, 0, 1),
			"   ",
			"   ",
			"XYX"
		))->setIngredient("X", Item::get(Item::WHEAT, 0, 2))->setIngredient("Y", Item::get(Item::DYE, 3, 1)));

		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::GOLDEN_APPLE, 0, 1),
			"XXX",
			"XYX",
			"XXX"
		))->setIngredient("X", Item::get(Item::GOLD_NUGGET, 0, 9))->setIngredient("Y", Item::get(Item::APPLE, 0, 1)));

		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::GOLDEN_APPLE, 1, 1),
			"XXX",
			"XYX",
			"XXX"
		))->setIngredient("X", Item::get(Item::GOLD_BLOCK, 0, 9))->setIngredient("Y", Item::get(Item::APPLE, 0, 1)));

		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::MUSHROOM_STEW, 0, 1),
			" X ",
			" Y ",
			" Z "
		))->setIngredient("X", Item::get(Item::RED_MUSHROOM, 0, 1))->setIngredient("Y", Item::get(Item::BROWN_MUSHROOM, 0, 1))->setIngredient("Z", Item::get(Item::BOWL, 0, 1)));

		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::PUMPKIN_PIE, 0, 1),
			"   ",
			"XY ",
			"Z  "
		))->setIngredient("X", Item::get(Item::PUMPKIN, 0, 1))->setIngredient("Y", Item::get(Item::EGG, 0, 1))->setIngredient("Z", Item::get(Item::SUGAR, 0, 1)));

		$this->registerRecipe((new ShapedRecipe(Item::get(Item::MELON_SEEDS, 0, 1),
			"X ",
			"  "
		))->setIngredient("X", Item::get(Item::MELON_SLICE, 0, 1)));

		$this->registerRecipe((new ShapedRecipe(Item::get(Item::PUMPKIN_SEEDS, 0, 4),
			"X ",
			"  "
		))->setIngredient("X", Item::get(Item::PUMPKIN, 0, 1)));

		$this->registerRecipe((new ShapedRecipe(Item::get(Item::RABBIT_STEW, 0, 1),
			" A ",
			"BCD",
			" E "
		))->setIngredient("A", Item::get(Item::COOKED_RABBIT, 0, 1))
		  ->setIngredient("B", Item::get(Item::CARROT, 0, 1))
		  ->setIngredient("C", Item::get(Item::BAKED_POTATO, 0, 1))
		  ->setIngredient("D", Item::get(Item::BROWN_MUSHROOM, 0, 1))
		  ->setIngredient("E", Item::get(Item::BOWL, 0, 1))
		);

		$this->registerRecipe((new ShapedRecipe(Item::get(Item::RABBIT_STEW, 0, 1),
			" A ",
			"BCD",
			" E "
		))->setIngredient("A", Item::get(Item::COOKED_RABBIT, 0, 1))
			->setIngredient("B", Item::get(Item::CARROT, 0, 1))
			->setIngredient("C", Item::get(Item::BAKED_POTATO, 0, 1))
			->setIngredient("D", Item::get(Item::RED_MUSHROOM, 0, 1))
			->setIngredient("E", Item::get(Item::BOWL, 0, 1))
		);
	}

	protected function registerArmor(){
		$types = [
			[Item::LEATHER, Item::FIRE, Item::IRON_INGOT, Item::DIAMOND, Item::GOLD_INGOT],
			[Item::LEATHER_CAP, Item::CHAIN_HELMET, Item::IRON_HELMET, Item::DIAMOND_HELMET, Item::GOLD_HELMET],
			[
				Item::LEATHER_TUNIC,
				Item::CHAIN_CHESTPLATE,
				Item::IRON_CHESTPLATE,
				Item::DIAMOND_CHESTPLATE,
				Item::GOLD_CHESTPLATE
			],
			[
				Item::LEATHER_PANTS,
				Item::CHAIN_LEGGINGS,
				Item::IRON_LEGGINGS,
				Item::DIAMOND_LEGGINGS,
				Item::GOLD_LEGGINGS
			],
			[Item::LEATHER_BOOTS, Item::CHAIN_BOOTS, Item::IRON_BOOTS, Item::DIAMOND_BOOTS, Item::GOLD_BOOTS],
		];
		$shapes = [
			[
				"XXX",
				"X X",
				"   "
			],
			[
				"X X",
				"XXX",
				"XXX"
			],
			[
				"XXX",
				"X X",
				"X X"
			],
			[
				"   ",
				"X X",
				"X X"
			]
		];
		for($i = 1; $i < 5; ++$i){
			foreach($types[$i] as $j => $type){
				$this->registerRecipe((new BigShapedRecipe(Item::get($type, 0, 1), ...$shapes[$i - 1]))->setIngredient("X", Item::get($types[0][$j], 0, 1)));
			}
		}
	}

	protected function registerWeapons(){
		$types = [
			[Item::WOODEN_PLANK, Item::COBBLESTONE, Item::IRON_INGOT, Item::DIAMOND, Item::GOLD_INGOT],
			[Item::WOODEN_SWORD, Item::STONE_SWORD, Item::IRON_SWORD, Item::DIAMOND_SWORD, Item::GOLD_SWORD],
		];
		for($i = 1; $i < 2; ++$i){
			foreach($types[$i] as $j => $type){
				$this->registerRecipe((new BigShapedRecipe(Item::get($type, 0, 1),
					" X ",
					" X ",
					" I "
				))->setIngredient("X", Item::get($types[0][$j], null))->setIngredient("I", Item::get(Item::STICK)));
			}
		}
		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::ARROW, 0, 1),
			" F ",
			" S ",
			" P "
		))->setIngredient("S", Item::get(Item::STICK))->setIngredient("F", Item::get(Item::FLINT))->setIngredient("P", Item::get(Item::FEATHER)));
		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BOW, 0, 1),
			" X~",
			"X ~",
			" X~"
		))->setIngredient("~", Item::get(Item::STRING))->setIngredient("X", Item::get(Item::STICK)));
	}

	protected function registerTools(){
		$types = [
			[Item::WOODEN_PLANK, Item::COBBLESTONE, Item::IRON_INGOT, Item::DIAMOND, Item::GOLD_INGOT],
			[Item::WOODEN_PICKAXE, Item::STONE_PICKAXE, Item::IRON_PICKAXE, Item::DIAMOND_PICKAXE, Item::GOLD_PICKAXE],
			[Item::WOODEN_SHOVEL, Item::STONE_SHOVEL, Item::IRON_SHOVEL, Item::DIAMOND_SHOVEL, Item::GOLD_SHOVEL],
			[Item::WOODEN_AXE, Item::STONE_AXE, Item::IRON_AXE, Item::DIAMOND_AXE, Item::GOLD_AXE],
			[Item::WOODEN_HOE, Item::STONE_HOE, Item::IRON_HOE, Item::DIAMOND_HOE, Item::GOLD_HOE],
		];
		$shapes = [
			[
				"XXX",
				" I ",
				" I "
			],
			[
				" X ",
				" I ",
				" I "
			],
			[
				"XX ",
				"XI ",
				" I "
			],
			[
				"XX ",
				" I ",
				" I "
			]
		];
		for($i = 1; $i < 5; ++$i){
			foreach($types[$i] as $j => $type){
				$this->registerRecipe((new BigShapedRecipe(Item::get($type, 0, 1), ...$shapes[$i - 1]))->setIngredient("X", Item::get($types[0][$j], null))->setIngredient("I", Item::get(Item::STICK)));
			}
		}
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::FLINT_AND_STEEL, 0, 1),
			" S",
			"F "
		))->setIngredient("F", Item::get(Item::FLINT))->setIngredient("S", Item::get(Item::IRON_INGOT)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::SHEARS, 0, 1),
			" X",
			"X "
		))->setIngredient("X", Item::get(Item::IRON_INGOT)));
	}

	/** 混凝土粉末(载体方块):4 沙 + 4 沙砾 + 1 染料 → 8 粉末,遇水硬化为混凝土 */
	protected function registerConcretePowder(){
		foreach(BlockCarrier::COLORS as $i => $color){
			$carrier = BlockCarrier::carrierFor($color . "_concrete_powder");
			$recipe = new ShapelessRecipe(Item::get($carrier[0], $carrier[1], 8));
			$recipe->addIngredient(Item::get(Item::SAND, 0, 4));
			$recipe->addIngredient(Item::get(Item::GRAVEL, 0, 4));
			$recipe->addIngredient(Item::get(Item::DYE, 15 - $i, 1)); //染料 meta 与色序反序
			$this->registerRecipe($recipe);
		}
	}

	/** 木材/植物装饰族载体配方(与 JavaCrafting 同步) */
	protected function registerDecorWood(){
		$carrier = function(string $name, int $count = 1){
			$c = BlockCarrier::carrierFor($name) ?? BlockCarrier::shapeCarrierFor($name);
			return Item::get($c[0], $c[1], $count);
		};
		//菌柄/红树原木 -> 4 木板
		foreach([["crimson_stem", "crimson_planks"], ["warped_stem", "warped_planks"],
			["crimson_hyphae", "crimson_planks"], ["warped_hyphae", "warped_planks"],
			["mangrove_log", "mangrove_planks"], ["mangrove_wood", "mangrove_planks"],
			["stripped_crimson_stem", "crimson_planks"], ["stripped_warped_stem", "warped_planks"],
			["stripped_mangrove_log", "mangrove_planks"], ["stripped_mangrove_wood", "mangrove_planks"]] as $pair){
			$recipe = new ShapelessRecipe($carrier($pair[1], 4));
			$recipe->addIngredient($carrier($pair[0]));
			$this->registerRecipe($recipe);
		}
		//楼梯/台阶/栅栏/栅栏门
		foreach(["crimson", "warped", "mangrove"] as $wood){
			$planks = $carrier($wood . "_planks");
			$this->registerRecipe((new BigShapedRecipe($carrier($wood . "_stairs", 4),
				"X  ", "XX ", "XXX"))->setIngredient("X", $planks));
			$this->registerRecipe((new ShapedRecipe($carrier($wood . "_slab", 6),
				"XXX", "   "))->setIngredient("X", $planks));
			$this->registerRecipe((new BigShapedRecipe($carrier($wood . "_fence", 3),
				"XSX", "XSX", "   "))->setIngredient("X", $planks)->setIngredient("S", Item::get(Item::STICK, 0, 1)));
			$this->registerRecipe((new BigShapedRecipe($carrier($wood . "_fence_gate", 1),
				"SXS", "SXS", "   "))->setIngredient("X", $planks)->setIngredient("S", Item::get(Item::STICK, 0, 1)));
		}
		//红地狱砖:2 地狱砖块 + 2 下界疣 -> 1;红地狱砖楼梯
		$recipe = new ShapelessRecipe($carrier("red_nether_bricks"));
		$recipe->addIngredient(Item::get(Item::NETHER_BRICK_BLOCK, 0, 2));
		$recipe->addIngredient(Item::get(Item::NETHER_WART, 0, 2));
		$this->registerRecipe($recipe);
		$this->registerRecipe((new BigShapedRecipe($carrier("red_nether_brick_stairs", 4),
			"X  ", "XX ", "XXX"))->setIngredient("X", $carrier("red_nether_bricks")));
		//灵魂火把:煤+木棍+灵魂沙/土 -> 4
		foreach([Item::SOUL_SAND, null] as $soul){
			$recipe = new ShapelessRecipe($carrier("soul_torch", 4));
			$recipe->addIngredient(Item::get(Item::COAL, 0, 1));
			$recipe->addIngredient(Item::get(Item::STICK, 0, 1));
			$recipe->addIngredient($soul === null ? $carrier("soul_soil") : Item::get($soul, 0, 1));
			$this->registerRecipe($recipe);
		}
		//灯笼/灵魂灯笼:8 铁粒围火把(铁粒无 PE 物品,借铁锭简化为 1 铁锭+火把)
		$recipe = new ShapelessRecipe($carrier("lantern"));
		$recipe->addIngredient(Item::get(Item::IRON_INGOT, 0, 1));
		$recipe->addIngredient(Item::get(Item::TORCH, 0, 1));
		$this->registerRecipe($recipe);
		$recipe = new ShapelessRecipe($carrier("soul_lantern"));
		$recipe->addIngredient(Item::get(Item::IRON_INGOT, 0, 1));
		$recipe->addIngredient($carrier("soul_torch"));
		$this->registerRecipe($recipe);
		//营火:3 木棍+煤+3 原木;灵魂营火换灵魂沙/土
		$this->registerRecipe((new BigShapedRecipe($carrier("campfire"),
			" S ", "SCS", "LLL"))->setIngredient("S", Item::get(Item::STICK, 0, 1))
			->setIngredient("C", Item::get(Item::COAL, 0, 1))->setIngredient("L", Item::get(Item::LOG, 0, 1)));
		$this->registerRecipe((new BigShapedRecipe($carrier("soul_campfire"),
			" S ", "SCS", "LLL"))->setIngredient("S", Item::get(Item::STICK, 0, 1))
			->setIngredient("C", Item::get(Item::SOUL_SAND, 0, 1))->setIngredient("L", Item::get(Item::LOG, 0, 1)));
		//骨块:9 骨粉;脚手架:6 竹+1 线 -> 6;竹子 -> 木棍
		$this->registerRecipe((new BigShapedRecipe($carrier("bone_block"),
			"XXX", "XXX", "XXX"))->setIngredient("X", Item::get(Item::DYE, 15, 1)));
		$this->registerRecipe((new BigShapedRecipe($carrier("scaffolding", 6),
			"B B", "BSB", "B B"))->setIngredient("B", $carrier("bamboo"))->setIngredient("S", Item::get(Item::STRING, 0, 1)));
		$recipe = new ShapelessRecipe(Item::get(Item::STICK, 0, 1));
		$recipe->addIngredient($carrier("bamboo", 2));
		$this->registerRecipe($recipe);
	}

	/** 红石补齐:活塞/粘性活塞/漏斗/比较器/观察者/标靶(recipes.json 同步收录) */
	protected function registerRedstone(){
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::PISTON, 0, 1),
			"PPP",
			"CIC",
			"CRC"))
			->setIngredient("P", Item::get(Item::WOODEN_PLANK, null, 1))
			->setIngredient("C", Item::get(Item::COBBLESTONE, 0, 1))
			->setIngredient("I", Item::get(Item::IRON_INGOT, 0, 1))
			->setIngredient("R", Item::get(Item::REDSTONE, 0, 1)));
		$sticky = new ShapelessRecipe(Item::get(Item::STICKY_PISTON, 0, 1));
		$sticky->addIngredient(Item::get(Item::SLIMEBALL, 0, 1));
		$sticky->addIngredient(Item::get(Item::PISTON, 0, 1));
		$this->registerRecipe($sticky);
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::HOPPER, 0, 1),
			"I I",
			"IHI",
			" I "))
			->setIngredient("I", Item::get(Item::IRON_INGOT, 0, 1))
			->setIngredient("H", Item::get(Item::CHEST, 0, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::COMPARATOR, 0, 1),
			" T ",
			"TQT",
			"SSS"))
			->setIngredient("T", Item::get(Item::REDSTONE_TORCH, 0, 1))
			->setIngredient("Q", Item::get(Item::QUARTZ, 0, 1))
			->setIngredient("S", Item::get(Item::STONE, 0, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::OBSERVER, 0, 1),
			"CCC",
			"RRQ",
			"CCC"))
			->setIngredient("C", Item::get(Item::COBBLESTONE, 0, 1))
			->setIngredient("R", Item::get(Item::REDSTONE, 0, 1))
			->setIngredient("Q", Item::get(Item::QUARTZ, 0, 1)));
		//标靶载体:砖块 meta 2
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::BRICKS_BLOCK, 2, 1),
			" R ",
			"RBR",
			" R "))
			->setIngredient("R", Item::get(Item::REDSTONE, 0, 1))
			->setIngredient("B", Item::get(Item::BRICKS_BLOCK, 0, 1)));
	}

	protected function registerFunctionalBlocks(){
		//功能方块载体(砖块45 meta3-11)简化配方
		$defs = [
			[3, Item::STRING, Item::WOOL],        //织布机
			[4, Item::PAPER, Item::COMPASS],      //制图台
			[5, Item::FLINT, Item::PLANKS],       //制箭台
			[6, Item::BOOK, Item::PLANKS],        //讲台
			[7, Item::DIAMOND, Item::PLANKS],     //唱片机
			[8, Item::GLASS, Item::OBSIDIAN],     //信标(下界之星替身玻璃)
			[9, Item::DIAMOND, Item::GLASS],      //潮涌核心(海洋之心替身)
			[10, Item::STICK, Item::STRING], //脚手架
			[11, Item::SNOWBALL, Item::SNOWBALL], //细雪(雪球合成近似)
		];
		foreach($defs as $d){
			//脚手架现行载体是梯子65:6,砖块45:10 已空出,旧写法会产出无名砖块
			$result = $d[0] === 10 ? BlockCarrier::carrierFor("scaffolding") : [Item::BRICKS_BLOCK, $d[0]];
			$recipe = new ShapelessRecipe(Item::get($result[0], $result[1], 1));
			$recipe->addIngredient(Item::get($d[1], 0, 1));
			$recipe->addIngredient(Item::get($d[2], 0, 1));
			$this->registerRecipe($recipe);
		}
	}

	protected function registerDyes(){
		/*$this->registerRecipe((new BigShapedRecipe(Item::get(Item::POTION, Potion::SWIFTNESS_TWO, 1),
			"XXX",
			"XXX",
			"XXX"
		))->setIngredient("X", Item::get(Item::COBBLESTONE, 0, 9)));*/
		for($i = 0; $i < 16; ++$i){
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::WOOL, 15 - $i, 1),
				"X ",
				"Y "
			))->setIngredient("X", Item::get(Item::DYE, $i, 1))->setIngredient("Y", Item::get(Item::WOOL, 0, 1)));
			$this->registerRecipe((new BigShapedRecipe(Item::get(Item::STAINED_CLAY, 15 - $i, 8),
				"YYY",
				"YXY",
				"YYY"
			))->setIngredient("X", Item::get(Item::DYE, $i, 1))->setIngredient("Y", Item::get(Item::HARDENED_CLAY, 0, 8)));
			//TODO: add glass things?
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::WOOL, 15 - $i, 1),
				"X ",
				"Y "
			))->setIngredient("X", Item::get(Item::DYE, $i, 1))->setIngredient("Y", Item::get(Item::WOOL, 0, 1)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::WOOL, 15 - $i, 1),
				"X ",
				"Y "
			))->setIngredient("X", Item::get(Item::DYE, $i, 1))->setIngredient("Y", Item::get(Item::WOOL, 0, 1)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::WOOL, 15 - $i, 1),
				"X ",
				"Y "
			))->setIngredient("X", Item::get(Item::DYE, $i, 1))->setIngredient("Y", Item::get(Item::WOOL, 0, 1)));
			$this->registerRecipe((new ShapedRecipe(Item::get(Item::CARPET, $i, 3),
				"XX"
			))->setIngredient("X", Item::get(Item::WOOL, $i, 2)));
		}
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 11, 2),
			"X"
		))->setIngredient("X", Item::get(Item::DANDELION, 0, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 15, 3),
			"X"
		))->setIngredient("X", Item::get(Item::BONE, 0, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 3, 2),
			"X ",
			"Y "
		))->setIngredient("X", Item::get(Item::DYE, 14, 1))->setIngredient("Y", Item::get(Item::DYE, 0, 1)));
		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::DYE, 3, 3),
			" X ",
			" Y ",
			" Z "
		))->setIngredient("X", Item::get(Item::DYE, 1, 1))->setIngredient("Y", Item::get(Item::DYE, 0, 1))->setIngredient("Z", Item::get(Item::DYE, 11, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 9, 2),
			"X ",
			"Y "
		))->setIngredient("X", Item::get(Item::DYE, 15, 1))->setIngredient("Y", Item::get(Item::DYE, 1, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 14, 2),
			"X ",
			"Y "
		))->setIngredient("X", Item::get(Item::DYE, 11, 1))->setIngredient("Y", Item::get(Item::DYE, 1, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 10, 2),
			"X ",
			"Y "
		))->setIngredient("X", Item::get(Item::DYE, 2, 1))->setIngredient("Y", Item::get(Item::DYE, 15, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 12, 2),
			"X ",
			"Y "
		))->setIngredient("X", Item::get(Item::DYE, 4, 1))->setIngredient("Y", Item::get(Item::DYE, 15, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 6, 2),
			"X ",
			"Y "
		))->setIngredient("X", Item::get(Item::DYE, 4, 1))->setIngredient("Y", Item::get(Item::DYE, 2, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 5, 2),
			"X ",
			"Y "
		))->setIngredient("X", Item::get(Item::DYE, 4, 1))->setIngredient("Y", Item::get(Item::DYE, 1, 1)));
		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::DYE, 13, 3),
			" X ",
			" Y ",
			" Z "
		))->setIngredient("X", Item::get(Item::DYE, 4, 1))->setIngredient("Y", Item::get(Item::DYE, 1, 1))->setIngredient("Z", Item::get(Item::DYE, 15, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 1, 1),
			"X"
		))->setIngredient("X", Item::get(Item::BEETROOT, 0, 1)));
		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::DYE, 13, 4),
			" X ",
			"Y Y",
			" Z "
		))->setIngredient("X", Item::get(Item::DYE, 15, 1))->setIngredient("Y", Item::get(Item::DYE, 1, 2))->setIngredient("Z", Item::get(Item::DYE, 4, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 13, 2),
			"X ",
			"Y "
		))->setIngredient("X", Item::get(Item::DYE, 5, 1))->setIngredient("Y", Item::get(Item::DYE, 9, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 8, 2),
			"X ",
			"Y "
		))->setIngredient("X", Item::get(Item::DYE, 0, 1))->setIngredient("Y", Item::get(Item::DYE, 15, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 7, 3),
			"X ",
			"YY"
		))->setIngredient("X", Item::get(Item::DYE, 0, 1))->setIngredient("Y", Item::get(Item::DYE, 15, 2)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::DYE, 7, 2),
			"X ",
			"Y "
		))->setIngredient("X", Item::get(Item::DYE, 0, 1))->setIngredient("Y", Item::get(Item::DYE, 8, 1)));
	}

	protected function registerIngots(){
		$ingots = [
			Item::GOLD_BLOCK => Item::GOLD_INGOT,
			Item::IRON_BLOCK => Item::IRON_INGOT,
			Item::DIAMOND_BLOCK => Item::DIAMOND,
			Item::EMERALD_BLOCK => Item::EMERALD,
			Item::REDSTONE_BLOCK => Item::REDSTONE_DUST,
			Item::COAL_BLOCK => Item::COAL,
			Item::HAY_BALE => Item::WHEAT,
			Item::GOLD_INGOT => Item::GOLD_NUGGET
		];
		foreach($ingots as $block => $ingot){
			$this->registerRecipe((new BigShapedRecipe(Item::get($ingot, 0, 9),
				"   ",
				" D ",
				"   "
			))->setIngredient("D", Item::get($block, 0, 1)));
			$this->registerRecipe((new BigShapedRecipe(Item::get($block, 0, 1),
				"GGG",
				"GGG",
				"GGG"
			))->setIngredient("G", Item::get($ingot, 0, 9)));
		}
		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::LAPIS_BLOCK, 0, 1),
			"GGG",
			"GGG",
			"GGG"
		))->setIngredient("G", Item::get(Item::DYE, 4, 9)));
		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::DYE, 4, 9),
			"   ",
			" L ",
			"   "
		))->setIngredient("L", Item::get(Item::LAPIS_BLOCK, 0, 1)));
	}

	protected function registerPotions(){
		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::BREWING_STAND, 0, 1),
			"   ",
			" B ",
			"CCC"
		))->setIngredient("B", Item::get(Item::BLAZE_ROD, 0, 1))->setIngredient("C", Item::get(Item::COBBLE, 0, 3)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::BLAZE_POWDER, 0, 2),
			"B ",
			"  "
		))->setIngredient("B", Item::get(Item::BLAZE_ROD, 0, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::MAGMA_CREAM, 0, 1),
			"BS",
			"  "
		))->setIngredient("B", Item::get(Item::BLAZE_ROD, 0, 1))->setIngredient("S", Item::get(Item::SLIMEBALL, 0, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::FERMENTED_SPIDER_EYE, 0, 1),
			"XY",
			" Z"
		))->setIngredient("X", Item::get(Item::SPIDER_EYE, 0, 1))->setIngredient("Y", Item::get(Item::SUGAR, 0, 1))->setIngredient("Z", Item::get(Item::BROWN_MUSHROOM, 0, 1)));
		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::GLISTERING_MELON, 0, 1),
			"YYY",
			"YXY",
			"YYY"
		))->setIngredient("X", Item::get(Item::MELON, 0, 1))->setIngredient("Y", Item::get(Item::GOLD_NUGGET, 0, 8)));
		$this->registerRecipe((new BigShapedRecipe(Item::get(Item::GOLDEN_CARROT, 0, 1),
			"YYY",
			"YXY",
			"YYY"
		))->setIngredient("X", Item::get(Item::CARROT, 0, 1))->setIngredient("Y", Item::get(Item::GOLD_NUGGET, 0, 8)));
	}

	public function sort(Item $i1, Item $i2){
		if($i1->getId() > $i2->getId()){
			return 1;
		}elseif($i1->getId() < $i2->getId()){
			return -1;
		}elseif($i1->getDamage() > $i2->getDamage()){
			return 1;
		}elseif($i1->getDamage() < $i2->getDamage()){
			return -1;
		}elseif($i1->getCount() > $i2->getCount()){
			return 1;
		}elseif($i1->getCount() < $i2->getCount()){
			return -1;
		}else{
			return 0;
		}
	}

	/**
	 * @param UUID $id
	 * @return Recipe
	 */
	public function getRecipe(UUID $id){
		$index = $id->toBinary();
		return isset($this->recipes[$index]) ? $this->recipes[$index] : null;
	}

	/**
	 * @return Recipe[]
	 */
	public function getRecipes(){
		return $this->recipes;
	}

	/**
	 * @return FurnaceRecipe[]
	 */
	public function getFurnaceRecipes(){
		return $this->furnaceRecipes;
	}

	/**
	 * @param Item $input
	 *
	 * @return FurnaceRecipe
	 */
	public function matchFurnaceRecipe(Item $input){
		if(isset($this->furnaceRecipes[$input->getId() . ":" . $input->getDamage()])){
			return $this->furnaceRecipes[$input->getId() . ":" . $input->getDamage()];
		}elseif(isset($this->furnaceRecipes[$input->getId() . ":?"])){
			return $this->furnaceRecipes[$input->getId() . ":?"];
		}
		return null;
	}


	/**
	 * @param Item $input
	 * @param Item $potion
	 *
	 * @return BrewingRecipe
	 */
	public function matchBrewingRecipe(Item $input, Item $potion){
		$subscript = $input->getId() . ":" . ($input->getDamage() === null ? "0" : $input->getDamage()) . ":" . $potion->getId() . ":" .($potion->getDamage() === null ? "0" : $potion->getDamage());
		if(isset($this->brewingRecipes[$subscript])){
			return $this->brewingRecipes[$subscript];
		}
		return null;
	}

	/**
	 * @param ShapedRecipe $recipe
	 */
	public function registerShapedRecipe(ShapedRecipe $recipe){
		$result = $recipe->getResult();
		$this->recipes[$recipe->getId()->toBinary()] = $recipe;
		$ingredients = $recipe->getIngredientMap();
		$hash = "";
		foreach($ingredients as $v){
			foreach($v as $item){
				if($item !== null){
					/** @var Item $item */
					$hash .= $item->getId() . ":" . ($item->getDamage() === null ? "?" : $item->getDamage()) . "x" . $item->getCount() . ",";
				}
			}
			$hash .= ";";
		}
		$this->recipeLookup[$result->getId() . ":" . $result->getDamage()][$hash] = $recipe;
	}

	/**
	 * @param ShapelessRecipe $recipe
	 */
	public function registerShapelessRecipe(ShapelessRecipe $recipe){
		$result = $recipe->getResult();
		$this->recipes[$recipe->getId()->toBinary()] = $recipe;
		$hash = "";
		$ingredients = $recipe->getIngredientList();
		usort($ingredients, [$this, "sort"]);
		foreach($ingredients as $item){
			$hash .= $item->getId() . ":" . ($item->getDamage() === null ? "?" : $item->getDamage()) . "x" . $item->getCount() . ",";
		}
		$this->recipeLookup[$result->getId() . ":" . $result->getDamage()][$hash] = $recipe;
	}

	/**
	 * @param FurnaceRecipe $recipe
	 */
	public function registerFurnaceRecipe(FurnaceRecipe $recipe){
		$input = $recipe->getInput();
		$this->furnaceRecipes[$input->getId() . ":" . ($input->getDamage() === null ? "?" : $input->getDamage())] = $recipe;
	}

	/**
	 * @param BrewingRecipe $recipe
	 */
	public function registerBrewingRecipe(BrewingRecipe $recipe){
		$input = $recipe->getInput();
		$potion = $recipe->getPotion();
		$this->brewingRecipes[$input->getId() . ":" . ($input->getDamage() === null ? "0" : $input->getDamage()) . ":" . $potion->getId() . ":" .($potion->getDamage() === null ? "0" : $potion->getDamage())] = $recipe;
	}

	/**
	 * @param ShapelessRecipe $recipe
	 * @return bool
	 */
	public function matchRecipe(ShapelessRecipe $recipe){
		if(!isset($this->recipeLookup[$idx = $recipe->getResult()->getId() . ":" . $recipe->getResult()->getDamage()])){
			return false;
		}
		$hash = "";
		$ingredients = $recipe->getIngredientList();
		usort($ingredients, [$this, "sort"]);
		foreach($ingredients as $item){
			$hash .= $item->getId() . ":" . ($item->getDamage() === null ? "?" : $item->getDamage()) . "x" . $item->getCount() . ",";
		}
		if(isset($this->recipeLookup[$idx][$hash])){
			return true;
		}
		$hasRecipe = null;
		foreach($this->recipeLookup[$idx] as $recipe){
			if($recipe instanceof ShapelessRecipe){
				if($recipe->getIngredientCount() !== count($ingredients)){
					continue;
				}
				$checkInput = $recipe->getIngredientList();
				foreach($ingredients as $item){
					$amount = $item->getCount();
					foreach($checkInput as $k => $checkItem){
						if($checkItem->equals($item, $checkItem->getDamage() === null ? false : true, $checkItem->getCompoundTag() === null ? false : true)){
							$remove = min($checkItem->getCount(), $amount);
							$checkItem->setCount($checkItem->getCount() - $remove);
							if($checkItem->getCount() === 0){
								unset($checkInput[$k]);
							}
							$amount -= $remove;
							if($amount === 0){
								break;
							}
						}
					}
				}
				if(count($checkInput) === 0){
					$hasRecipe = $recipe;
					break;
				}
			}
			if($hasRecipe instanceof Recipe){
				break;
			}
		}
		return $hasRecipe !== null;
	}

	/**
	 * @param Recipe $recipe
	 */
	public function registerRecipe(Recipe $recipe){
		$recipe->setId(UUID::fromData(++self::$RECIPE_COUNT, $recipe->getResult()->getId(), $recipe->getResult()->getDamage(), $recipe->getResult()->getCount(), $recipe->getResult()->getCompoundTag()));
		if($recipe instanceof ShapedRecipe){
			$this->registerShapedRecipe($recipe);
		}elseif($recipe instanceof ShapelessRecipe){
			$this->registerShapelessRecipe($recipe);
		}elseif($recipe instanceof FurnaceRecipe){
			$this->registerFurnaceRecipe($recipe);
		}
	}

	/**
	 * 下界合金线(回移植):4 碎片 + 4 金锭 -> 合金锭;钻石装备 + 合金锭 -> 下界合金装备。
	 * 无锻造台,借无序合成实现升级,附魔/耐久不保留(与 JavaCrafting 一致)。
	 * 远古残骸(黑曜石 49:1 载体)熔炼出碎片;9 锭合成下界合金块
	 * (铁块 42:1 载体)及拆解。recipes.json 同步收录供 json 模式使用。
	 */
	protected function registerNetherite(){
		$ingot = new ShapelessRecipe(Item::get(Item::NETHERITE_INGOT, 0, 1));
		$ingot->addIngredient(Item::get(Item::NETHERITE_SCRAP, 0, 4));
		$ingot->addIngredient(Item::get(Item::GOLD_INGOT, 0, 4));
		$this->registerRecipe($ingot);

		$upgrades = [
			Item::DIAMOND_SWORD => Item::NETHERITE_SWORD,
			Item::DIAMOND_SHOVEL => Item::NETHERITE_SHOVEL,
			Item::DIAMOND_PICKAXE => Item::NETHERITE_PICKAXE,
			Item::DIAMOND_AXE => Item::NETHERITE_AXE,
			Item::DIAMOND_HOE => Item::NETHERITE_HOE,
			Item::DIAMOND_HELMET => Item::NETHERITE_HELMET,
			Item::DIAMOND_CHESTPLATE => Item::NETHERITE_CHESTPLATE,
			Item::DIAMOND_LEGGINGS => Item::NETHERITE_LEGGINGS,
			Item::DIAMOND_BOOTS => Item::NETHERITE_BOOTS,
		];
		foreach($upgrades as $diamond => $netherite){
			$recipe = new ShapelessRecipe(Item::get($netherite, 0, 1));
			$recipe->addIngredient(Item::get($diamond, null, 1)); //任意耐久
			$recipe->addIngredient(Item::get(Item::NETHERITE_INGOT, 0, 1));
			$this->registerRecipe($recipe);
		}

		//远古残骸(49:1)熔炼 -> 下界合金碎片(canonical 1002)
		$this->registerFurnaceRecipe(new FurnaceRecipe(
			Item::get(Item::NETHERITE_SCRAP, 0, 1),
			Item::get(Item::OBSIDIAN, 1, 1)
		));

		//9 合金锭 -> 下界合金块(铁块 42:1 载体);拆解反之
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::IRON_BLOCK, 1, 1),
			"III",
			"III",
			"III"
		))->setIngredient("I", Item::get(Item::NETHERITE_INGOT, 0, 1)));
		$unpack = new ShapelessRecipe(Item::get(Item::NETHERITE_INGOT, 0, 9));
		$unpack->addIngredient(Item::get(Item::IRON_BLOCK, 1, 1));
		$this->registerRecipe($unpack);
	}

	/**
	 * 石材装饰整族(第二批回移植,载体方块见 BlockCarrier):
	 * 抛光/砖/瓦 2x2、楼梯 6→4、台阶 3→6、墙 6→6、雕纹=2 台阶竖叠,
	 * 裂纹/平滑玄武岩/深板岩本体走熔炼。recipes.json 与 JavaCrafting 同步收录。
	 */
	protected function registerStoneDecor(){
		$item = function(string $name, int $count = 1){
			$c = BlockCarrier::carrierFor($name);
			return Item::get($c[0], $c[1], $count);
		};
		$shaped = function(string $result, int $count, string $ingredient, array $pattern) use ($item){
			$recipe = new ShapedRecipe($item($result, $count), ...$pattern);
			$recipe->setIngredient("X", $item($ingredient));
			$this->registerRecipe($recipe);
		};
		foreach([
			["cobbled_deepslate", "polished_deepslate"], ["polished_deepslate", "deepslate_bricks"],
			["deepslate_bricks", "deepslate_tiles"], ["blackstone", "polished_blackstone"],
			["polished_blackstone", "polished_blackstone_bricks"], ["packed_mud", "mud_bricks"],
			["basalt", "polished_basalt"],
		] as $pair){
			$shaped($pair[1], 4, $pair[0], ["XX", "XX"]);
		}
		$shaped("chiseled_deepslate", 1, "deepslate_brick_slab", ["X", "X"]);
		$shaped("chiseled_polished_blackstone", 1, "polished_blackstone_brick_slab", ["X", "X"]);
		$shaped("moss_carpet", 3, "moss_block", ["XX"]);
		$packed = new ShapelessRecipe($item("packed_mud"));
		$packed->addIngredient($item("mud"));
		$packed->addIngredient(Item::get(Item::WHEAT, 0, 1));
		$this->registerRecipe($packed);
		foreach([
			["cobbled_deepslate", "cobbled_deepslate"], ["polished_deepslate", "polished_deepslate"],
			["deepslate_bricks", "deepslate_brick"], ["deepslate_tiles", "deepslate_tile"],
			["blackstone", "blackstone"], ["polished_blackstone", "polished_blackstone"],
			["polished_blackstone_bricks", "polished_blackstone_brick"], ["mud_bricks", "mud_brick"],
		] as $family){
			$shaped($family[1] . "_stairs", 4, $family[0], ["X  ", "XX ", "XXX"]);
			$shaped($family[1] . "_slab", 6, $family[0], ["XXX"]);
			$shaped($family[1] . "_wall", 6, $family[0], ["XXX", "XXX"]);
		}
		foreach([
			["cobbled_deepslate", "deepslate"], ["deepslate_bricks", "cracked_deepslate_bricks"],
			["deepslate_tiles", "cracked_deepslate_tiles"],
			["polished_blackstone_bricks", "cracked_polished_blackstone_bricks"],
			["basalt", "smooth_basalt"],
		] as $pair){
			$this->registerFurnaceRecipe(new FurnaceRecipe($item($pair[1]), $item($pair[0])));
		}
	}

	protected function registerShulkerFirework(){
		//潜影盒:潜影壳/箱子/潜影壳 纵列(原版配方);染色配方不做(无序合成会丢内容 NBT)
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::SHULKER_BOX, 0, 1),
			"S",
			"C",
			"S"
		))->setIngredient("S", Item::get(Item::SHULKER_SHELL, 0, 1))
			->setIngredient("C", Item::get(Item::CHEST, 0, 1)));
		//烟花火箭:纸 + 1/2/3 火药 -> 3 个 Flight 1/2/3(原版)
		for($flight = 1; $flight <= 3; ++$flight){
			$recipe = new ShapelessRecipe(Item::get(Item::FIREWORK_ROCKET, $flight, 3));
			$recipe->addIngredient(Item::get(Item::PAPER, 0, 1));
			$recipe->addIngredient(Item::get(Item::GUNPOWDER, 0, $flight));
			$this->registerRecipe($recipe);
		}
	}

	/** 盾牌/弩配方(回移植 canonical 1012/1013;三叉戟无配方) */
	protected function registerShieldCrossbow(){
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::SHIELD, 0, 1),
			"WIW",
			"WWW",
			" W "
		))->setIngredient("W", Item::get(Item::WOODEN_PLANKS, null, 1))
		  ->setIngredient("I", Item::get(Item::IRON_INGOT, 0, 1)));
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::CROSSBOW, 0, 1),
			"SIS",
			"THT",
			" S "
		))->setIngredient("S", Item::get(Item::STICK, 0, 1))
		  ->setIngredient("I", Item::get(Item::IRON_INGOT, 0, 1))
		  ->setIngredient("T", Item::get(Item::STRING, 0, 1))
		  ->setIngredient("H", Item::get(Item::TRIPWIRE_HOOK, 0, 1)));
	}
	/** 杂项回移植批配方:铜/材料/食物/功能方块载体(见 BlockCarrier 分配表) */
	protected function registerMiscContent(){
		//载体一律经 BlockCarrier::carrierFor(name) 取现行分配,禁止手写旧 (id,meta):
		//旧分配已被深板岩/新木种等整族占用(如铜块旧石头7=深板岩,拆解会刷铜锭)
		$carrier = function(string $name, int $count = 1){
			$c = BlockCarrier::carrierFor($name);
			return Item::get($c[0], $c[1], $count);
		};
		//熔炼:粗矿->锭,羊肉,海带(干海带原料用甘蔗替身无海带方块,简化为甘蔗烧干海带)
		$this->registerFurnaceRecipe(new FurnaceRecipe(Item::get(Item::COPPER_INGOT, 0, 1), Item::get(Item::RAW_COPPER, 0, 1)));
		$this->registerFurnaceRecipe(new FurnaceRecipe(Item::get(Item::IRON_INGOT, 0, 1), Item::get(Item::RAW_IRON, 0, 1)));
		$this->registerFurnaceRecipe(new FurnaceRecipe(Item::get(Item::GOLD_INGOT, 0, 1), Item::get(Item::RAW_GOLD, 0, 1)));
		$this->registerFurnaceRecipe(new FurnaceRecipe(Item::get(Item::COOKED_MUTTON, 0, 1), Item::get(Item::MUTTON, 0, 1)));
		$this->registerFurnaceRecipe(new FurnaceRecipe(Item::get(Item::DRIED_KELP, 0, 1), Item::get(Item::SUGARCANE, 0, 1)));
		//铜矿石载体熔炼出铜锭(挖矿直接掉粗铜,此为整块熔炼路径)
		$this->registerFurnaceRecipe(new FurnaceRecipe(Item::get(Item::COPPER_INGOT, 0, 1), $carrier("copper_ore")));

		//铁粒 <-> 铁锭
		$this->registerRecipe((new ShapedRecipe(Item::get(Item::IRON_INGOT, 0, 1),
			"III", "III", "III"
		))->setIngredient("I", Item::get(Item::IRON_NUGGET, 0, 1)));
		$unpack = new ShapelessRecipe(Item::get(Item::IRON_NUGGET, 0, 9));
		$unpack->addIngredient(Item::get(Item::IRON_INGOT, 0, 1));
		$this->registerRecipe($unpack);

		//铜块 9 铜锭 <-> 拆解;切制铜 4 铜块 -> 4
		$this->registerRecipe((new ShapedRecipe($carrier("copper_block"),
			"III", "III", "III"
		))->setIngredient("I", Item::get(Item::COPPER_INGOT, 0, 1)));
		$unpack = new ShapelessRecipe(Item::get(Item::COPPER_INGOT, 0, 9));
		$unpack->addIngredient($carrier("copper_block"));
		$this->registerRecipe($unpack);
		$this->registerRecipe((new ShapedRecipe($carrier("cut_copper", 4),
			"II", "II"
		))->setIngredient("I", $carrier("copper_block")));
		//粗矿块
		foreach([[Item::RAW_COPPER, "raw_copper_block"], [Item::RAW_IRON, "raw_iron_block"], [Item::RAW_GOLD, "raw_gold_block"]] as $pair){
			$this->registerRecipe((new ShapedRecipe($carrier($pair[1]),
				"III", "III", "III"
			))->setIngredient("I", Item::get($pair[0], 0, 1)));
			$unpack = new ShapelessRecipe(Item::get($pair[0], 0, 9));
			$unpack->addIngredient($carrier($pair[1]));
			$this->registerRecipe($unpack);
		}
		//蜜脾块 4 蜜脾;蜂蜜块 4 蜂蜜瓶
		$this->registerRecipe((new ShapedRecipe($carrier("honeycomb_block"),
			"II", "II"
		))->setIngredient("I", Item::get(Item::HONEYCOMB, 0, 1)));
		$this->registerRecipe((new ShapedRecipe($carrier("honey_block"),
			"II", "II"
		))->setIngredient("I", Item::get(Item::HONEY_BOTTLE, 0, 1)));

		//功能方块载体
		$shaped = function($result, $rows, $ingredients){
			$recipe = new ShapedRecipe($result, ...$rows);
			foreach($ingredients as $key => $ing){
				$recipe->setIngredient($key, $ing);
			}
			$this->registerRecipe($recipe);
		};
		//木桶:6 木板+2 木台阶(用木板替)
		$shaped($carrier("barrel"), ["P P", "P P", "PPP"], ["P" => Item::get(Item::WOODEN_PLANK, null, 1)]);
		//堆肥桶:7 木台阶(木板替)
		$shaped($carrier("composter"), ["P P", "P P", "PPP"], ["P" => Item::get(Item::WOODEN_PLANK, null, 1)]);
		//烟熏炉:熔炉+4 原木
		$shaped($carrier("smoker"), [" L ", "LFL", " L "], ["L" => Item::get(Item::TRUNK, null, 1), "F" => Item::get(Item::FURNACE, 0, 1)]);
		//高炉:熔炉+5 铁锭+3 平滑石头(石头替)
		$shaped($carrier("blast_furnace"), ["III", "IFI", "SSS"], ["I" => Item::get(Item::IRON_INGOT, 0, 1), "F" => Item::get(Item::FURNACE, 0, 1), "S" => Item::get(Item::STONE, 0, 1)]);
		//砂轮:2 木棍+石台阶+2 木板
		$shaped($carrier("grindstone"), ["S S", " P ", "P P"], ["S" => Item::get(Item::STICK, 0, 1), "P" => Item::get(Item::WOODEN_PLANK, null, 1)]);
		//织布机:2 线+2 木板
		$shaped($carrier("loom"), ["SS", "PP"], ["S" => Item::get(Item::STRING, 0, 1), "P" => Item::get(Item::WOODEN_PLANK, null, 1)]);
		//讲台:书+4 木台阶+书架(木板替书架简化)
		$shaped($carrier("lectern"), ["PPP", " B ", " P "], ["P" => Item::get(Item::WOODEN_PLANK, null, 1), "B" => Item::get(Item::BOOK, 0, 1)]);
		//钟:金锭+木棍+金块(铁块替金块简化为金锭x4)
		$shaped($carrier("bell"), [" S ", "GGG", " G "], ["S" => Item::get(Item::STICK, 0, 1), "G" => Item::get(Item::GOLD_INGOT, 0, 1)]);
		//磁石:下界合金锭+8 錾制石砖(石砖替)
		$shaped($carrier("lodestone"), ["SSS", "SNS", "SSS"], ["S" => Item::get(Item::STONE_BRICK, null, 1), "N" => Item::get(Item::NETHERITE_INGOT, 0, 1)]);
		//重生锚:6 哭泣黑曜石(黑曜石替)+3 荧石
		$shaped($carrier("respawn_anchor"), ["OOO", "GGG", "OOO"], ["O" => Item::get(Item::OBSIDIAN, 0, 1), "G" => Item::get(Item::GLOWSTONE_BLOCK, 0, 1)]);
		//唱片机:8 木板+钻石
		$shaped($carrier("jukebox"), ["PPP", "PDP", "PPP"], ["P" => Item::get(Item::WOODEN_PLANK, null, 1), "D" => Item::get(Item::DIAMOND, 0, 1)]);
		//制图台:2 纸+4 木板;制箭台:2 燧石+4 木板;切石机:铁锭+3 石头
		$shaped($carrier("cartography_table"), ["PP", "WW", "WW"], ["P" => Item::get(Item::PAPER, 0, 1), "W" => Item::get(Item::WOODEN_PLANK, null, 1)]);
		$shaped($carrier("fletching_table"), ["FF", "WW", "WW"], ["F" => Item::get(Item::FLINT, 0, 1), "W" => Item::get(Item::WOODEN_PLANK, null, 1)]);
		$shaped($carrier("stonecutter"), [" I ", "SSS"], ["I" => Item::get(Item::IRON_INGOT, 0, 1), "S" => Item::get(Item::STONE, 0, 1)]);
		//蜂箱:6 木板+3 蜜脾
		$shaped($carrier("beehive"), ["PPP", "HHH", "PPP"], ["P" => Item::get(Item::WOODEN_PLANK, null, 1), "H" => Item::get(Item::HONEYCOMB, 0, 1)]);
		//标靶:干草块(小麦替)+4 红石
		$shaped($carrier("target"), [" R ", "RWR", " R "], ["R" => Item::get(Item::REDSTONE, 0, 1), "W" => Item::get(Item::WHEAT, 0, 1)]);

		//望远镜:2 铜锭+紫水晶碎片;拴绳:4 线+粘液球 -> 2;光灵箭:箭+4 荧石粉 -> 2
		$shaped(Item::get(Item::SPYGLASS, 0, 1), [" A ", " C ", " C "], ["A" => Item::get(Item::AMETHYST_SHARD, 0, 1), "C" => Item::get(Item::COPPER_INGOT, 0, 1)]);
		$shaped(Item::get(Item::LEAD, 0, 2), ["SS ", "SLS", "  S"], ["S" => Item::get(Item::STRING, 0, 1), "L" => Item::get(Item::SLIMEBALL, 0, 1)]);
		$shaped(Item::get(Item::SPECTRAL_ARROW, 0, 2), [" G ", "GAG", " G "], ["G" => Item::get(Item::GLOWSTONE_DUST, 0, 1), "A" => Item::get(Item::ARROW, 0, 1)]);
		//干海带块无载体,跳过;命名牌/山羊角无合成(战利品/掉落来源待补)
	}
}
