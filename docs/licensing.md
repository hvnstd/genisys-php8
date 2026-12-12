# 许可证与归属清单

> 本文档是 2026-12-12 对仓库现状的事实核查记录，不是法律意见。分发（发布 phar/二进制/公开仓库）前请自行确认。
> 核查基线：`integration/batch1`。文件头统计方法：扫描各目录 PHP 文件前 2000 字节的许可证声明与 `@author` 标签。

## 1. 整体结论

- 仓库根 `LICENSE` 是 **GPL-3.0 全文**（619 行）。整体分发时按 GPL-3.0 处理是当前最稳妥的口径。
- 活代码 `src/` 是**混合许可证**：PocketMine 血统文件带 LGPL-3.0-or-later 头，Genisys/iTX 新增文件带 GPL-3.0-or-later 头，还有一批无文件头。LGPL 代码可以并入 GPL 作品分发（LGPL-3.0 §2 允许按 GPL 条款再分发），所以根 LICENSE 用 GPL-3.0 与文件头不冲突；但**逐文件的 LGPL 头不要删**，它们是上游的归属声明。
- Java 互通层源自对 BigBrother（LGPL-3.0）的改写/参考，见 §4。当前文件头已统一成 PocketMine LGPL 头，**没有 BigBrother 归属声明**，这是本清单标出的主要合规缺口，建议补（见 §7）。
- `pm5/` 是 PocketMine-MP 5 的 LGPL-3.0 快照（已于 2026-12-12 移除）；本节仅作历史记录。

## 2. 活代码 `src/`（1127 个 PHP 文件）

| 文件头 | 数量 | 典型来源 |
|---|---|---|
| LGPL-3.0-or-later（PocketMine ASCII 头） | 823 | PocketMine-MP 原生代码，`@author PocketMine Team` 803 个 |
| GPL-3.0-or-later（Genisys ASCII 头） | 187 | Genisys/iTX 新增，`@author iTX Technologies` 154 个 |
| 无许可证头 | 95 | 见下 |
| LGPL + 明确 Copyright 行 | 22 | `src/spl/` 20 个（PocketMine-SPL，Copyright 2014 PocketMine Team）；2 个 FastTransfer（Copyright 2015 Shoghi Cervantes） |

`@author` 分布：PocketMine Team 803、iTX Technologies 154、无 128、PeratX 21、PocketMine-iTX Team & iTX Technologies LLC. 15，另有 GenisysPro / happy163 / H4PM Team / ImagicalMine Team 各 1 个——说明血统里还混过 ImagicalMine、GenisysPro 等分支的零星文件，逐个追溯成本高，按所在目录的头声明处理。

无文件头的 95 个包括 `CrashDump.php` 等老 PocketMine 文件（上游本身就没头）和本移植新增文件。它们没有独立许可证声明，分发时随仓库根 GPL-3.0 处理；新增文件建议补头，避免继续扩大无头集合。

第三方单文件：

- `src/pocketmine/compat/Spyc.php` — Spyc 0.6.2 YAML 解析，**MIT**（Copyright 2005-2011 Chris Wanstrath / Vlad Andersen），文件头完整，保留即可。
- `src/pocketmine/compat/pmmpthread-adapter.php`、`pthreads-shim.php`、`yaml-polyfill.php` — 本移植新增，LGPL 头。

## 3. 上游血统

```
PocketMine-MP（LGPL-3.0，shoghicp / PocketMine Team）
  └─ Genisys 0.14.x（iTX Technologies / 轻梦工作室，新增代码 GPL-3.0；README 自述
  │    "unofficial version of PocketMine-MP modified by DREAM STUDIO and iTX Technologies LLC"）
  │    └─ RevivalTeam/Genisys0.14（0.14 分支维护）
  └─ 本仓库 genisys-php8（PHP 8 移植 + Java 1.19.2 互通层）
```

- README 下半部是原版 Genisys 的历史 README（iTXTech/Genisys），其中的下载/CI 链接指向上游，不构成本仓库的分发承诺。
- Genisys 上游把新增代码置于 GPL-3.0、PocketMine 原生代码保持 LGPL-3.0，这就是 §2 混合头的由来。

## 4. Java 互通层 `src/pocketmine/network/java/`（15 个文件）

- 作者自述：该层由 **shoghicp 的 BigBrother**（Java 客户端进 PocketMine 的插件，**LGPL-3.0**）改写而来；`AGENTS.md` 亦记录了对 BigBrother phar 的只读对照审计（2026-11-14），结论为架构参考、协议字段不照抄。
- 现状：15 个文件中 11 个带 PocketMine LGPL 头，4 个无头（`JavaBlockMap.php`、`JavaCommandSender.php`、`JavaCrafting.php`、`JavaEntityMap.php`）；**全仓 `src/` 内无 "BigBrother" 字样**，无 shoghicp 归属声明。
- 合规含义：
  - 若属 LGPL 代码的衍生作品：LGPL-3.0 要求保留版权/许可证声明、标明修改、衍生部分同许可证分发。并入本仓库按 GPL-3.0 整体分发本身没问题（LGPL→GPL 单向兼容），但**归属声明缺失**是实打实的缺口。
  - 若属 clean-room 重写（只借架构与协议事实）：协议事实不受版权保护，义务轻得多，但举证责任在自己；作者已公开自述"从 BigBrother 改过来的"，按衍生作品口径处理更诚实也更安全。
  - 建议动作（§7）：在互通层加归属声明（文件头或本目录 README），注明源自 BigBrother（shoghicp，LGPL-3.0）、本实现为改写。

## 5. 数据资源 `src/pocketmine/resources/java1.19.2/`

- 7 个 JSON：`blocks/items/biomes/entities/packet-ids/protocol/version.json`，`AGENTS.md` 记录来源为 **minecraft-data 1.19.2**（PrismarineJS/minecraft-data，**MIT**）。
- 现状：目录内无 LICENSE/归属文件。MIT 要求分发时保留版权与许可声明——建议在该目录补一个 `LICENSE-minecraft-data.txt`（MIT 全文 + PrismarineJS 版权行）或在本文件注明（本节即为注明，但随数据文件一起分发时目录内声明更可靠）。
- 数据内容本身是 Mojang 游戏的事实数据（方块/物品/协议 ID 表）；minecraft-data 以 MIT 发布其整理成果。本项目不分发 Mojang 的美术/音频资产。Minecraft 商标归 Mojang/Microsoft，本项目为非官方作品，README 已有此声明。

## 6. 非活代码目录（历史记录）

| 目录 | 内容 | 许可证 |
|---|---|---|
| `pm5/`（12M，1498 个 PHP） | PocketMine-MP 5.44.4 开发版完整快照 | LGPL-3.0（`pm5/LICENSE` 全文 + `composer.json` 声明 `"license": "LGPL-3.0"`，文件头全 LGPL）。已移除；移除前若公开仓库，等于再分发一份 PMMP 源码，LGPL 义务（保留声明、提供源码）由快照本身满足，但无必要且增加体积 |
| `src.bak/`（5.9M）、`src.bak-shim/`（6.0M） | 移植过程的源码快照 | 与 `src/` 相同的混合头分布；已于 2026-12-12 移除，历史由 git 保存 |

`tools-port/`、`tests/` 的脚本无版权头，随仓库 GPL-3.0。

## 7. 风险点与建议动作（按优先级）

1. **BigBrother 归属缺失**（§4）：互通层加归属声明。成本最低、消除最大不确定性。
2. **minecraft-data 归属**（§5）：数据目录补 MIT 声明文件。
3. **无头文件继续增长**：新增文件统一补 LGPL 或 GPL 头（二选一并保持一致；新代码若想与整体一致用 GPL-3.0-or-later，想保留被 LGPL 项目复用的可能用 LGPL-3.0-or-later——这是维护者的产品决定，本文不替选）。
4. **混合头的误读风险**：有人可能只看根 LICENSE 以为全仓 GPL、或只看文件头以为全仓 LGPL。本文档即为对照表，README 建议链到此处。
5. **插件生态提示**：服务端整体 GPL 分发时，第三方插件若与核心构成衍生/链接关系，其许可证需与 GPL 兼容；这是 PocketMine 系老问题（PMMP 本体 LGPL 正是为放宽此点），本仓库因 Genisys 血统已是 GPL 口径，插件作者需知悉。
6. **商标**：Genisys/PocketMine/Minecraft 名称使用保持"非官方 fork"表述，不要暗示官方背书。

## 8. 分发检查清单（发布前）

- [ ] 根 `LICENSE`（GPL-3.0）随包
- [x] BigBrother 归属声明已补（§7.1，2026-12-12：`src/pocketmine/network/java/README.md` + 4 个无头文件补 LGPL 头）
- [x] minecraft-data MIT 声明随数据文件（§7.2，2026-12-12：`src/pocketmine/resources/java1.19.2/LICENSE-minecraft-data.txt`）
- [x] `pm5/`、`src.bak*` 已移除（2026-12-12）
- [ ] phar/二进制附带对应源码获取方式（GPL 要求）
- [ ] README 非官方声明保留


## 9. 无头文件处置（2026-12-12 补齐）

- 本仓新增文件已补 GPL-3.0-or-later 头：`block/BlockCarrier.php`、女巫/变体实体与 `WitchAI`、下界合金物品 11 个；Java 互通层 4 个无头文件补 LGPL 头 + BigBrother 归属（见该目录 README）。
- 以下 73 个为历史文件（上游 PocketMine/Genisys 本身无头），未擅自加头，分发随根 GPL-3.0；如需逐文件声明应先追溯来源：

```
src/pocketmine/CrashDump.php
src/pocketmine/block/BrownMushroomBlock.php
src/pocketmine/block/Camera.php
src/pocketmine/block/FlowerPot.php
src/pocketmine/block/LitPumpkin.php
src/pocketmine/block/NetherBrickFence.php
src/pocketmine/block/PoweredRail.php
src/pocketmine/block/Pumpkin.php
src/pocketmine/block/Rail.php
src/pocketmine/block/RedMushroomBlock.php
src/pocketmine/block/SlimeBlock.php
src/pocketmine/block/WallSign.php
src/pocketmine/command/defaults/BanCidCommand.php
src/pocketmine/command/defaults/BancidbynameCommand.php
src/pocketmine/command/defaults/BanipbynameCommand.php
src/pocketmine/command/defaults/CaveCommand.php
src/pocketmine/command/defaults/ExtractPharCommand.php
src/pocketmine/command/defaults/ExtractPluginCommand.php
src/pocketmine/command/defaults/LoadPluginCommand.php
src/pocketmine/command/defaults/MakePluginCommand.php
src/pocketmine/command/defaults/MakeServerCommand.php
src/pocketmine/command/defaults/PardonCidCommand.php
src/pocketmine/command/defaults/SummonCommand.php
src/pocketmine/entity/Bat.php
src/pocketmine/entity/Blaze.php
src/pocketmine/entity/Boat.php
src/pocketmine/entity/CaveSpider.php
src/pocketmine/entity/Chicken.php
src/pocketmine/entity/Cow.php
src/pocketmine/entity/Creeper.php
src/pocketmine/entity/Egg.php
src/pocketmine/entity/Enderman.php
src/pocketmine/entity/FishingHook.php
src/pocketmine/entity/FlyingAnimal.php
src/pocketmine/entity/IronGolem.php
src/pocketmine/entity/Lightning.php
src/pocketmine/entity/Mooshroom.php
src/pocketmine/entity/Ocelot.php
src/pocketmine/entity/Painting.php
src/pocketmine/entity/Pig.php
src/pocketmine/entity/Sheep.php
src/pocketmine/entity/Skeleton.php
src/pocketmine/entity/Slime.php
src/pocketmine/entity/SnowGolem.php
src/pocketmine/entity/Spider.php
src/pocketmine/entity/Wolf.php
src/pocketmine/entity/ZombieVillager.php
src/pocketmine/entity/ai/AIHolder.php
src/pocketmine/entity/ai/ChickenAI.php
src/pocketmine/entity/ai/CowAI.php
src/pocketmine/entity/ai/CreeperAI.php
src/pocketmine/entity/ai/IronGolemAI.php
src/pocketmine/entity/ai/PigAI.php
src/pocketmine/entity/ai/PigZombieAI.php
src/pocketmine/entity/ai/SheepAI.php
src/pocketmine/entity/ai/SkeletonAI.php
src/pocketmine/entity/ai/ZombieAI.php
src/pocketmine/event/player/PlayerExperienceChangeEvent.php
src/pocketmine/event/player/PlayerHungerChangeEvent.php
src/pocketmine/event/player/PlayerTextPreSendEvent.php
src/pocketmine/item/Boat.php
src/pocketmine/item/Camera.php
src/pocketmine/item/EnchantingBottle.php
src/pocketmine/item/Item.php
src/pocketmine/item/Minecart.php
src/pocketmine/item/Painting.php
src/pocketmine/level/generator/populator/WaterPit.php
src/pocketmine/level/sound/TNTPrimeSound.php
src/pocketmine/network/protocol/PlayerInputPacket.php
src/pocketmine/network/protocol/SetPlayerGameTypePacket.php
src/pocketmine/plugin/FolderPluginLoader.php
src/pocketmine/scheduler/DServerTask.php
src/synapse/network/synlib/SynapseClient.php
```
