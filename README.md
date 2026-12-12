# genisys-php8 — Genisys 0.14.x 的 PHP 8 移植 + Java 1.19.2 互通

本仓库是 Genisys 0.14.x（Minecraft: Pocket Edition 0.14.3 服务端，PocketMine-MP 分支，上游已于 2019 年停止维护）的现代化移植，包含两部分工作：

- **PHP 8 移植**：原 PHP 7 + pthreads 3.x 代码移植到 PHP 8。真线程模式使用 PHP 8.5 ZTS + pmmpthread 6.3，经 `src/pocketmine/compat/pmmpthread-adapter.php` 适配层桥接旧 pthreads API；无线程扩展时自动回退到单线程 shim（`pthreads-shim.php`）+ yaml polyfill。
- **Java Edition 1.19.2 互通层**：`src/pocketmine/network/java/` 内置 Java 协议 760 监听（TCP 25565），Java 原版客户端可进入 PE 0.14 世界游玩（方块/物品/区块/实体/容器双向翻译）。PE 侧监听端口见 `server.properties`（本地配置为 27557）。

**内容原则**：canonical 是服务器自己的内容集，不是任一客户端版本。同一物品/方块/实体，PE 端看替身（借贴图/id/meta + 改名），Java 端看真身，数值与行为由服务端权威决定。2026-12-12 第一批回移植已合入：下界合金全套（canonical 物品 ID 1001–1011，含远古残骸/锻造台）、混凝土与混凝土粉末 16 色（方块载体框架，借空闲 meta）、不死图腾、经验修补、女巫与凋灵骷髅/流浪者/尸壳变体、Java 端战斗冷却与移动校验（双端公平）、Java 附魔台接核心附魔系统、钓鱼战利品表。

2026-12-12 第二批（integration/batch2，24 包合并）已合入：末地维度+末影龙+末影水晶（出口门龙死后激活、龙蛋载体）、下界猪灵/蛮兵/疣猪兽/炽足兽/凋灵与群系、深板岩/黑石/新木种等装饰方块族、马/驴/骡/盔甲架/幻翼/溺尸与氛围海洋末地生物（潜影贝等）、村民交易（修补书来源）/流浪商人/袭击/监守者、潜影盒/鞘翅/烟花、盾牌+副手/弩/三叉戟、红石活塞/漏斗/比较器/观察者/标靶、铜氧化/新食物/滞留药箭/新效果/命名牌拴绳、功能方块群（木桶/高炉/砂轮/织布机/讲台/信标等）、末影珍珠投掷传送、表单 API、世界备份、Java 命令自目标；基底加固（启动自检/持久化损坏隔离/网络畸形包/RakLib 可靠性/tick 隔离/命令与权限/异步池）。canonical 物品 ID 已扩展到 1044（表见 AGENTS.md）。多处为简化实现（袭击波次、猪灵以物易物、功能方块菜单等），且载体 meta 渲染未经 PE 真机验证，不要按原版完整度宣传。

**运行时要求**：两条路。①真线程：自带运行时 `bin/php/`（PHP 8.5 ZTS + pmmpthread 6.3，含 yaml/sockets/sqlite3/curl/openssl/mbstring；该目录被 `.gitignore` 忽略、不随仓库分发，需自行构建或获取，启动脚本 `start.sh` / `start-mac.command` 均按此布局查找）。②单线程 shim：系统 PHP 8 直接运行，需要 sockets、curl、sqlite3、zlib 扩展（yaml 缺失时自动使用 polyfill），异步任务同步执行，适合开发与小规模测试。仓库内只有 `src/` 一棵活代码树；原 `src.bak/`、`src.bak-shim/` 对照快照与 `pm5/` 参考树已于 2026-12-12 移除（前者需要时从 git 历史 853318b 取回，后者见 `docs/pm5-reference.md`）。详细背景与已知坑见 `AGENTS.md`。

**验证状态（如实）**：第一批 2026-12-12 在 Linux PHP 8.4 shim 路径验证：`src/` 全量 lint、离线测试五件套通过、冒烟启动 PE 与 Java 双监听正常。第二批集成在本机无 PHP 环境下完成合并与语义裁决（括号平衡/重复定义/载体与 ID 唯一性脚本自查），**尚未跑 lint 与离线测试、尚未冒烟启动**，需在有 PHP 8.4 的机器上跑 `bash tests/ci.sh`（lint + 12 件离线测试 + 冒烟）确认。**尚未真机验证**：PE 0.14.3 客户端对载体 meta 与替身贴图的渲染、Java 1.19.2 客户端的下界合金/图腾/附魔台/交易/末地实际交互、移动校验手感；真线程（pmmpthread）路径在当前环境无实测。GitHub Actions（`.github/workflows/ci.yml`）在 PHP 8.4/8.5 上跑 lint 与离线测试。

---

以下为原版 Genisys 的 README（历史文档，其中的下载/CI/Docker 链接指向原上游项目，不适用于本移植）：

# Genisys (创世纪) - Advanced Minecraft: Pocket Edition Server for 0.14.0-0.14.3 versions
 
### Build status
Travis-CI: [![Travis-CI](https://img.shields.io/travis/iTXTech/Genisys/master.svg)](https://travis-ci.org/iTXTech/Genisys)  
GitLab CI: [![GitLab CI](https://gitlab.com/itxtech/genisys/badges/master/build.svg)](https://gitlab.com/itxtech/genisys/builds)
 
### Downloads
You can download zipped source file to use this edited genisys software or
you can get prebuilt phar from [GitLab](https://gitlab.com/itxtech/genisys/builds).
(Gitlab link is for downloading original genisys software,not this edited).
### Installation
If you are on Linux, use Docker to install Genisys.

[![Docker Pulls](https://img.shields.io/docker/pulls/itxtech/docker-env-genisys.svg)](https://hub.dockenr.com/r/itxtech/docker-env-genisys/) 
See [wiki](https://github.com/iTXTech/Genisys/wiki/Use-Docker-to-run-Genisys) for more details.

For other platform, see below.

## Contents

* [English Version](#english-version)
* [中文版本](#中文版本)

## English Version

* One Core to rule anything
* This core is an unofficial version of PocketMine-MP modified by DREAM STUDIO and iTX Technologies LLC.
* Genisys is only a fork of PocketMine-MP and all original codes are written by PocketMine Team.
* [Download php7 for Genisys](https://github.com/iTXTech/PHP-Genisys/)
* [Download Genisys Installer for Windows](https://raw.githubusercontent.com/iTXTech/Genisys-Installer/master/setup.exe)
* Feel free to create a Pull Request or open an Issue. English and Chinese are both welcome. Use English to communicate with more people.

### Acknowledgements
* Some features are merged from **@boybook**'s **FCCore**
* Skull, FlowerPot are based on ImagicalMine's work
* AIs are based on **@Zzm317**'s amazing MyOwnWorld.
* Painting and Brewing Stand are translated from Nukkit Project
* Furnace was fixed by **@MagicDroidX**
* Rail and Powered Rails were written by **@happy163**
* Nether door was written by **JJLeo**
* Base food system is based on **Katana**
* Base weather system was written by **@Zzm317** and rewritten by **@PeratX**
* **@FENGberd**'s encouragement
* Our leaders are **@ishitatsuyuki** and **@jasonczc**

### License
Most codes are made by PocketMine team and licensed under GPLv3. Some AI is proprietary, copy is prohibited.

### Official Development Documentation
[Genisys Official Development Documentation Page](http://docs.mcper.cn/en-US/)

### Features
* Performance optimization (Let 100+ players join in a server)
* Bug fix in PocketMine-MP
* Weather
* Experience
* More Effects
* Redstone (Button, Lever, Pressure Plate, Redstone Wire, Redstone Torch and more)
* Nether (Red sky!)
* Rail & Powered Rail
* Minecart (doesn't follow rails)
* Boat
* More Doors
* Potions
* Splash Potions
* Anvil
* Better Crafting
* Better Inventory
* More Items
* Hunger (Based on Katana)
* AI (Based on MOW)
* More commands
  - bancid
  - bancidbyname
  - banipbyname
  - ms
  - extractplugin
  - makeplugin
  - pardoncid
  - weather
  - extractphar
  - loadplugin
  - lvdat
  - biome
  - xp
  - setblock
  - fill
  - summon
* FolderPluginLoader
* Monster Spawner
* Item Frame
* Dispenser and Dropper
* Colorful Sheep
* Multiple types of Boat, Villager and Rabbit
* Enchantment
* Brewing
* Enchantment effects
* NOTICE: Please edit **genisys.yml** to enable all the features, including Redstone, MobAI, Nether and so on.

### To-Do List
* Improve Potions
* Improve Redstone
* Fishing
* New AI for all creatures
* LevelDB support for Windows

### Servers (for mcpe 0.14x.Some servers may support only mcpe 0.14.3 version.)
https://minecraftpocket-servers.com/version/0_14_3_alpha/

## 中文版本

* 一个核心统治一切。
* 此内核为 PocketMine-MP 的非官方版，由 轻梦工作室 与 iTX Tech 联合优化。
* 创世纪 仅为 PocketMine-MP 项目的分支，PocketMine-MP 所有原始代码均由 PocketMine 小组编写。
* [点击获取 php7](https://github.com/iTXTech/PHP-Genisys/tree/master/php7)
* [点击获取 Genisys Installer for Windows](https://raw.githubusercontent.com/iTXTech/Genisys-Installer/master/setup.exe)
* 欢迎创建 Pull Request。请使用中文或者英文进行交流（但为了交流方便，请尽量使用英文进行交流）。

### 鸣谢
* 一些功能来自 **@boybook** 的 **FCCore**
* 头颅、花盆的相关代码由 ImagicalMine 编写；
* 生物 AI 的相关代码基于 **@Zzm317**  令人惊奇的 MyOwnWorld 编写；
* 画、酿造台的相关代码从 Nukkit 项目重写；
* 熔炉的相关代码及其 Bug 由 **@MagicDroidX** 编写与修复；
* 铁轨、充能铁轨的相关代码由 **@happy163** 编写；
* 地狱门的相关代码由 **JJLeo** 编写；
* 饥饿系统的相关代码基于 **Katana** 的代码编写；
* 基本天气系统的相关代码由 **@Zzm317** 编写，由 **@PeratX** 重写；
* 感谢 **@FENGberd** 的支持与鼓励；
* 我们的项目负责人为 **@ishitatsuyuki** 及 **@jasonczc**。

### 开发者文档
[点击这里进入开发者文档](http://docs.mcper.cn/zh-CN/)

### 特性
* 性能提升（允许 100+ 的玩家加入服务器）
* 修复 PocketMine-MP 的 Bug
* 天气系统
* 经验系统
* 更多的（药水）效果
* 红石系统（按钮、拉杆、压力板、红石（线）、红石火把，更多待添加）
* 地狱（红色的天空！）
* 铁轨、充能铁轨
* 矿车（暂时还不能在轨道上运行）
* 船
* 更多的门
* 药水
* 喷溅型药水
* 铁毡
* 更好的合成
* 更好的物品栏
* 更多的物品
* 饥饿系统（基于 Katana 的代码）
* 生物 AI（基于 MOW 的代码）
* 更多的指令
  - bancid（按设备编号或玩家 ID）
  - banip（按 IP 或玩家 ID）
  - ms
  - DevTools 相关指令（打包与解包插件）
  - pardoncid
  - weather
  - loadplugin
  - lvdat
  - xp
  - setblock
  - fill
  - summon
* 文件夹插件加载器
* 刷怪箱
* 物品展示柜
* 发射器和投掷器
* 五彩缤纷的羊
* 不同种类的船，村民和兔子
* 原版附魔
* 酿造
* 附魔效果
* 注意: 请编辑 **genisys.yml** 来启用红石、生物AI和地狱等功能。

### 计划表
* 完善 药水
* 完善 红石系统
* 加入 钓鱼
* 用于所有生物的新 AI
* Windows 的 LevelDB 支持


### 服务器
（以下是我们个人搭建的服务器，供测试参观。事实上，其他许多使用 Genisys 搭建的服务器以及其维护水平可能比我们更专业、高效。）

#### BeerMc 小游戏
地址: beermc.com  
端口: 19132
