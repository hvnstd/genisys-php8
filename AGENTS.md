# AGENTS.md — genisys-php8 工作区说明

## 仓库是什么

Genisys 0.14.x(RevivalTeam fork 的 `0.14x` 分支,上游最后提交 2019-07)——Minecraft: Pocket Edition 服务端,PocketMine-MP 的分支。已移植到 PHP 8 并内置 Java 1.19.2 互通层。本仓库是 git 仓库(无 Composer,自带 ClassLoader);`src/` 是唯一活代码。

## 内容与载体规则(2026-12-12 第二批集成 integration/batch2 后)

- **canonical = 服务器内容集**:不是 0.14 也不是 1.19。同一物品/方块/实体,PE 端看替身(借贴图/id/meta+改名),Java 端看真身,数值行为服务端权威。双端公平:Java 端不能有 PE 端做不到的机制优势(攻击冷却/距离、移动校验已按此收紧;PE 无副手/滑翔物理是客户端硬限制,已用主手举盾/服务端滑翔模拟降级)。
- **canonical 物品 ID 表(只追加不改,新物品从 1045 起,先在此登记)**:服务端背包/容器/存档存 canonical ID;PE 线缆在 `BinaryStream::putSlot/getSlot` 单点换替身+NBT 标记 `genisys_item`(表 `Item::PE_SUBSTITUTES`),Java 名表 `JavaBlockMap::PE_ITEMS` 必须同步。
  - 1001–1011 下界合金(锭/碎片/剑/锹/镐/斧/锄/头盔/胸甲/护腿/靴子)
  - 1012–1033 杂项批:铜锭/粗铜/粗铁/粗金/铁粒/甜浆果/发光浆果/干海带/生羊肉/熟羊肉/蜂蜜瓶/紫颂果/滞留药水/药箭/光灵箭/命名牌/拴绳/望远镜/山羊角/磁石指南针/蜜脾/紫水晶碎片
  - 1034 潜影盒(meta=颜色 0 未染色,1-16 白..黑)/1035 鞘翅/1036 烟花火箭(meta=Flight 1-3)/1037 潜影壳
  - 1038 盾牌/1039 弩/1040 三叉戟/1041 末影之眼/1042 末影珍珠/1043 下界之星/1044 幻翼膜
  - 第二批集成前各包曾撞号 1012–1015,已统一重排为上表;旧存档若有撞号期物品按 misc 段解释。
- **方块载体分配只追加不改**(改分配=破坏已有存档):注册表 `src/pocketmine/block/BlockCarrier.php`(整方块 `add()` + 形状载体 `addShape()`/`SHAPE_CARRIERS` 两套 API 互通),meta 0 永远留载体本体。已分配:
  - 第一批:混凝土(圆石 4:1-15+砖块 45:1)、混凝土粉末(沙砾 13:1-15+沙子 12:2)、远古残骸 49:1、下界合金块 42:1、锻造台 58:1
  - 石材装饰:深板岩系石头 1:7-15、黑石/凝灰岩/方解石/玄武岩/滴水石石砖 98:4-15、泥砖 45:12(45:2 让给标靶)、泥巴/泥坯/苔藓块泥土 3:3-5、苔藓地毯雪层 78:8、深层矿石各自矿石 meta1(铜矿/深层铜矿铁矿石 15:2/3,掉粗铜 2-5);形状载体:楼梯借现有楼梯 id bit3、台阶 182 type1-7+泥砖台阶双木台阶 157:7、墙石墙 139:2-9
  - 木材/植物:木板 5:6-15、原木 17:12-14、树叶2 161:2/3、树苗 6:6/7、枯灌木 32:1/2、高草 31:3-7、下界岩 87:1-6、灵魂沙 88:1、菌丝 110:1-4、萤石 89:1-7、石英 155:5、火把 50:6-12、熔炉 61:6/7、栅栏 85:6-8、台阶 158:6/7+红树台阶双石台阶 43:10、脚手架梯子 65:6;绯红楼梯丛林楼梯 136 bit3、红地狱砖楼梯金合欢 163 bit3、诡异/红树楼梯 134/135 bit3、栅栏门 107/183/184 bit3
  - 铜系/功能(集成重分配):铜氧化族下界岩 87:7-15+涂蜡灵魂沙 88:2-8、粗矿块/木桶末地石 121:2-5、堆肥桶/烟熏炉/高炉/砂轮/钟/磁石/重生锚萤石 89:8-14、切石机/蜂箱/蜂巢/蜜脾块/蜂蜜块砂岩 24:5-9、织布机/制图台/制箭台/讲台/唱片机/信标/潮涌核心/细雪砖块 45:3-9 与 45:11(45:10 空)、标靶 45:2、龙蛋末地石 121:1
  - 载体 meta 的 PE 客户端渲染未经真机验证,清单 `docs/block-carrier-probe.md`,启用新段前先探活。门/活板门/按钮/压力板/告示牌新木种 meta 位已满,暂橡木替身。
- **实体借模型**:`JavaEntityMap::CLASS_MAP` 以实体类为键(95 条,变体借 PE 模型、Java 显示真身);新实体加一行并同步 `tools-port/test-java-entity-map.php` 变体表/计数,不要再往 PE_NETWORK id 表里塞变体。注册顺序:借模型变体先于本体(同 NETWORK_ID)。
- **Java 窗口 ID**:0 背包/1 工作台/2 熔炉/3 箱子/4 酿造台/5 附魔台/6 铁砧/7 商人(村民+流浪商人同框架)/8 通用容器(漏斗/发射器/投掷器/驴箱)/13 切石机/14 织布机/15 制图台/16 讲台/17 信标。Boss 血条统一注册表 `JavaSession::syncBossBars`(龙/凋灵/袭击/监守者多源)。
- **第二批内容清单**:末地+龙+水晶(出口门龙死后激活)、下界猪灵/蛮兵/疣猪兽/炽足兽/凋灵+群系、村民交易(修补书来源)/流浪商人、袭击/监守者/守卫者、实体二三批(马/驴/骡/盔甲架/展示框/幻翼/溺尸/潜影贝/熊猫/蜜蜂等氛围海洋末地生物)、潜影盒/鞘翅/烟花、盾牌副手/弩/三叉戟、红石活塞/漏斗/比较器/观察者/标靶、铜氧化/食物/滞留药箭/新效果/命名牌拴绳、功能方块群、表单 API、世界备份、Java 命令自目标。已知简化见各包报告与 README;真机验证清单 `docs/block-carrier-probe.md` + `docs/command-smoke-checklist.md`。
- 鉴权:项目决定不需要,不要实现登录鉴权/白名单类功能。

## BigBrother 参考实现与当前兼容层审计(2026-11-14)

`~/Downloads/PC连接PE插件.phar` 已安全解包到临时目录 `/tmp/bigbrother-inspect` 进行只读对照。它是旧 Java 协议实现，不能直接搬用旧 packet ID/旧 ChunkData 格式；可借鉴的架构行为是桌面玩家应尽量复用 PE 原生 `Player`/`Level` 操作链。

本轮当前代码修复/验证:
- `JavaChunkSerializer`:普通 block 单值 palette、biome 单值 palette、空区块单值 palette均写 `bits=0 + palette value + VarInt(0)` zero-long storage；此前少该 VarInt 会使 1.19.2 客户端从 section 开始错位，最终 `IndexOutOfBoundsException`、区块被丢弃、玩家掉虚空。
- `JavaSession`:出生中心区块在 Join Game 前准备，外围限流；空占位可被真实区块替换；Java 挖掘/放置距离和 sequence ack；优先调用 PE `Level::useBreakOn/useItemOn`，仅异常 fallback；实体纯旋转/head、速度、FallingSand meta；PE 玩家攻击距离/PvP/存活和标准 attack 事件。
- `JavaFrameDecoder/JavaBinaryStream`:压缩后长度严格校验、VarInt 第五字节高位校验；独立 framing 审计 `tools-port/test-java-framing-audit.php` 目前 189 passed / 0 failed。
- 当前区块字节测试 `tools-port/test-java-chunk-single-value.php` 7 项全部通过；Java 目录和修改核心文件 lint 通过。

BigBrother 对照确认仍值得后续补的协议行为(不阻塞基本生存):Java→PE 投掷物实体(箭/雪球/鸡蛋/药水)、船控制输入映射、PE 玩家潜行/冲刺/挥臂 metadata、完整 PE 原生虚拟玩家上下文(目前 JavaSession 是兼容层 fallback)。这些需单独设计，不能照抄旧版 BigBrother 的协议字段。

**配置统一**:FRP 关闭时 `server-port=27557`、`pe-udp-port=27557`、`rak-port=27557`;局域网与远程玩家共用同一本地 UDP 端口，Java 独立 TCP 25565。启动脚本正常模式不设置调试/禁用光照/biome/dump 环境变量。

## 目录结构

- `src/pocketmine/` — 服务端核心;入口 `PocketMine.php`,核心类 `Server.php`、`Player.php`,协议包在 `network/protocol/`
- `src/raklib/` — RakNet UDP 传输层(独立命名空间 `raklib\`,底层库,一般不要混改)
- `src/spl/` — 自带 ClassLoader / BaseClassLoader,配合 `src/pocketmine/CompatibleClassLoader.php`;**不用 Composer 自动加载**
- `src/synapse/` — Synapse 多服桥接客户端
- `bin/php/` — 本地运行时(PHP 8.5 ZTS + pmmpthread 6.3 等),**不在仓库内**:仓库绝不提交 bin/ 与任何二进制(.gitignore 已全覆盖),运行时由使用者自备,见 `docs/running.md`
- `src/pocketmine/compat/` — 并发兼容层:`pmmpthread-adapter.php`(真线程:全局 Threaded/Volatile/Collectable/Thread/Worker/ThreadedLogger 家族 + PTHREADS_* 常量桥 + autoload 桥)与 `pthreads-shim.php`(NTS 单线程模拟,已无对应运行时,保留备用)、`yaml-polyfill.php`(Spyc,zts85 自带 yaml 用不到)
- ~~`src.bak/` / `src.bak-shim/` / `pm5/`~~ — 三棵对照/参考树已于 2026-12-12 移除,仓库只有 `src/` 一棵源码树;bak 快照从 git 历史取(`git show 853318b:src.bak/...`),PM5 对照见 `docs/pm5-reference.md`,不要再整棵塞回仓库
- `tools-port/` — 离线回归测试(`test-*.php`,CI 跑 12 件套)与 ping 工具;一次性批量修复/扫描脚本已归档到 `tools-port/archive/`
- `tests/ci.sh` — lint `src/` + 隔离目录冒烟启动(可用 `PHP_BIN` 指定 PHP);离线回归在 `tools-port/test-*.php`(codec/framing/chunk/known-bugs/entity-map 等),GitHub Actions 跑 lint+离线测试

## 常用命令(Windows)

```bat
:: 启动服务端(真线程,启动约 2 秒)
bin\php\php.exe -c bin\php src\pocketmine\PocketMine.php --no-wizard

:: 可见窗口方式启动
start "Genisys" cmd /k "chcp 65001 >nul && cd /d C:\Users\Administrator\Desktop\genisys-php8 && bin\php\php.exe -c bin\php src\pocketmine\PocketMine.php"

:: 语法检查 / 全量 lint
bin\php\php.exe -l <file>
Get-ChildItem -Recurse -Filter *.php src | ForEach-Object { bin\php\php.exe -l $_.FullName }
```

## 关键约束 / 坑

### PHP 8.6 兼容移植(已完成,启动验证通过)

原 0.14.x 是 PHP 7 + pthreads 3.x 代码,为在 8.6.0RC4(NTS,无线程扩展)上启动做了整层移植,改动前快照原在 `src.bak/`(已移除,见 git 历史 853318b),批量修复脚本在 `tools-port/`(scan / fix-braces / fix-backticks / fix-nullable / fix-nullable-undo):

- `src/pocketmine/compat/pthreads-shim.php` — **单线程模拟层**(全局类 `\Threaded/\Volatile/\Thread/\Worker/\Collectable/ThreadedLogger 层级` + PTHREADS_* 常量):线程协调原语全部退化为空操作;`Worker::stack()` 同步执行 AsyncTask(区块生成等变同步);`Threaded` 遍历语义 = 对象属性 + 容器数据(getIterator 用 Closure::bind 拿全量属性)
- `src/pocketmine/compat/yaml-polyfill.php` + `Spyc.php` — 无 yaml 扩展时提供 `yaml_parse/yaml_emit` 系函数与 `YAML_*` 常量
- `PocketMine.php` / `raklib/RakLib.php` 的扩展检查改为:真扩展(pthreads/pmmpthread)或 shim 任一可用即放行
- 语法级修复:172 处 `{}` 老式偏移 → `[]`(tokenizer 精确转换,不伤字符串插值);`Void`→`VoidGenerator`(文件同步改名)、`Object`→`GeneratorObject` 类名;47+3 处反引号 shell 语法 → `shell_exec()`;mcrypt → openssl
- 运行时修复:388 处隐式 nullable 参数加 `?`;`spl_object_hash`(8.6 弃用)→ `spl_object_id`;`Item::get()` 的 meta 强转 int(JSON 配方数据是字符串);`Biome::generateBiomeColor` 浮点位运算;`Level::$unloadQueue` 未初始化;`AsyncTask::cleanObject` 用 Closure::bind 清私有属性;`ServerKiller`/`php_uname("i")` 等

### pmmpthread 真线程迁移(当前架构,启动验证通过)

运行时为 PHP 8.5 ZTS + pmmpthread 6.3,0.14 代码经 `compat/pmmpthread-adapter.php` 适配层桥接到 `pmmp\thread\` 命名空间。2026-12-13 在 woe PHP 8.5.0 ZTS + pmmpthread 6.3.0 实测全通(CI lint 1223 + 离线 16/16 + 冒烟 Done 0.17s 双监听/命令/phar/停机),修正了 stubs 时代的几处误判,要点:

- **全局类桥**:适配层定义全局 `Threaded`(extends ThreadSafe + 内部 ThreadSafeArray 实现数组语义)、`Volatile`、`Collectable`(abstract extends Runnable,供 AsyncTask 继承)、`Thread`/`Worker`(补 quit/collector 兼容)、`ThreadedLogger` 家族;`PTHREADS_*` 常量映射到 `pmmp\thread\Thread::*`
- **autoload 桥(重大坑)**:pmmp 线程里 `spl_autoload_register([$obj,"method"])` 和闭包回调都报 "Invalid callback, no array or string given",**只有字符串函数名可用**;函数经 INHERIT_FUNCTIONS 由线程继承,loader 实例经 `Thread::getSharedGlobals()`(pmmp 的跨线程共享数组)传递——普通 `global` 变量不跨线程
- **ThreadSafe 属性限制**:不可存数组、普通对象、resource(抛 `NonThreadSafeValueError`),**数组默认值构造即 fatal**(shim 状态须 static 持有,如 JavaNetServer);`RakLibServer::$loadPaths` 用 serialize 字符串化、`RakLibServer::$sessionManager` 改为 run() 线程内局部变量、`AsyncTask` 改 `extends \Collectable` + 异常用 `getCurrentThread()` 找 Worker
- **子线程里 `STDIN`/`STDOUT` 常量未定义**(CLI 常量不随 INHERIT_CONSTANTS 继承):控制台线程用线程局部 `fopen("php://stdin")` 非阻塞句柄 + fread 切行(fgets 在管道半行时阻塞,quit/join 死锁)
- **Worker 自带 `shutdown():bool`/`unstack():?Runnable`/`collector(Runnable):bool`**(stubs 误判不存在):空闲 worker 停在 next_task cond_wait,notify 唤不醒,必须原生 shutdown() 才能退出;adapter 覆盖签名必须与原生一致,否则类加载即 fatal
- **`foreach` ThreadSafeArray 在线程内正常**(旧 "Invalid callback" 记录已不存在);`Threaded::toArray()` 走迭代器保留稀疏键(按 0..count-1 offsetGet 会读空洞丢元素);`AsyncTask::cleanObject` 改显式属性列表(pmmp 属性遍历返回 `\0` 前缀 mangled 名,不可动态访问)
- **AsyncTask 失败收口**:crash/开始前取消/worker 终止走 `onFailure(Server)`(替代 onCompletion),有 waiter/队列状态的子类必须在此释放(Generation/Population 清区块队列、JavaChunk 释放 waiter);运行中/完成后 cancelRun 不丢结果(skippedRun 快照);worker 重生/扩容后 AsyncPool 补发全部 Level 生成器注册,AsyncWorker::run() 每 worker 初始化 Block/Biome/Item 静态表
- `run()` 必须声明 `: void`(Runnable 抽象);10 处已批量;`start(int $options)` 必填(0.14 垫片已传)
- `ThreadManager` 改为普通 PHP 类(仅主线程读写,对象引用同进程天然可见;原 Volatile 动态属性存对象的写法依赖已移除的序列化魔法)

### 迁移后的行为变化(相对 shim 时代)

- **控制台**:原生线程 `fgets(STDIN)` 阻塞读,**中文输入可用**(Windows 原生行编辑/输入法),不再需要 FFI 轮询
- **网络**:raklib 原生线程循环恢复(`RakLibServer::run` 原生架构),step 化逻辑已删
- **异步**:AsyncTask 真异步执行,启动约 2 秒(shim 时代 6 秒+)
- **控制台命令分发(原版行为)**:控制台输入**一律当命令执行**(未知命令报错),聊天用 `say xxx`——曾做过"首词是命令就执行否则广播"的智能分发,已按用户要求撤销
- **Windows 控制台读取的两个死结(不要再走)**:①`stream_select` 对 stdin 永远失败(Windows 只支持 socket);②PHP 8.5 CLI 启动会自动把控制台输入代码页设为 65001,老 conhost 的 cooked read 在 65001 下损坏 CJK(粘贴中文得 e0e0e0 坏字节)。现状:Windows 分支用线程内 `fopen("php://stdin")` 局部句柄阻塞 fgets + GB18030→UTF-8 转换(英文可靠,中文待验证);曾试过的 msvcrt `_getch/_putch`(IME 上屏变单字节垃圾)、绑定 $this 的闭包回调均失败
- **Java 1.19.2 ↔ PE 0.14 互通层(2026-11 已完整实现,详见下节)**:Java 原版客户端可进服生存;早期 GenisysBridge 插件骨架已移除,现以 `src/pocketmine/network/java/` 内置监听实现
- PHP 8 的 override 签名检查是致命错(如 `PlayerInventory::clearAll($send = true)`);ArrayAccess/Countable/IteratorAggregate 实现已全库加 `#[\ReturnTypeWillChange]`
- **弃用通知治理**:`PocketMine.php` 的 `error_reporting(E_ALL & ~E_DEPRECATED)` 兜底 + 全库坐标位移动作显式 `(int)` 化(约 130 处);`spl_object_hash` → `spl_object_id`;`SplObjectStorage::contains/attach/detach` → `isset/赋值/unset`(注意:`Inventory::contains(Item)` 是业务方法,不是 SplObjectStorage,勿改)
- 服务器端口在 `server.properties` 的 `server-port`(mac 本地 27557;FRP 开启时由 `genisys.yml` 的 `frp.pe-udp-port`/`frp.rak-port` 分别控制实际监听/对外宣告)。**FRP 内网穿透教训**:RakNet 握手包内嵌端口号,FRP remote_port 与 local 端口**必须一致**,否则能 ping 通但连不上;macOS 内核 UDP socket 卡死(无进程持有、SO_REUSEADDR/REUSEPORT 均无效)只能重启系统清除
- **工具脚本教训**:tools-port 的批量脚本用 str_replace 时 replacement 里 `\$` 会插入字面反斜杠(str_replace 不解释转义),曾造成 `$this->x` 变 `this->x` 的大面积语法破坏,靠 fix-shifts3 + 手工修复恢复;写批量脚本前先想清楚转义
- 日志:MainLogger 真线程写盘循环恢复(原生 run);"Done (x.xxxs)!" 是启动成功标志
- 2026-12-12 全仓审计修复已合入(传输限流、区块序列化、PE 事务、持久化、JavaSession 生命周期/玩家数据持久化/容器锁、RCON 重写等);鉴权类发现按项目决定忽略

### Java 互通层(PE 0.14 ↔ Java 1.19.2,mac shim 架构下验证通过)

**架构**:`src/pocketmine/network/java/` — `JavaNetServer`(25565 TCP 监听,主线程非阻塞轮询)、`JavaSession`(1.19.2 状态机 + 每 tick 同步)、`JavaInterface`(PE↔Java 事件总线)、`JavaCodec`(registry codec NBT)、`JavaChunkSerializer`(区块翻译)、`JavaBlockMap`(方块状态翻译器)、`JavaEntityMap`(实体类型)、`JavaBinaryStream/JavaNbt/JavaFrameDecoder`。资源在 `src/pocketmine/resources/java1.19.2/`(blocks/items/biomes/entities/packet-ids/protocol.json,来自 minecraft-data 1.19.2)。

**方块状态翻译器(JavaBlockMap,世界一致的根基)**:
- 1.19.2 状态 id 打包规则(经 mcmeta 1.19.2 全量 578/578 方块实证):属性按 blocks.json states 数组顺序(字母序)、**首属性为最高位**、**布尔枚举 [true,false](true=0)**;`stateId = minStateId + 首位制编码`;`stateProps()` 逆解(末属性最低位取模)
- PE→Java:覆盖 **PE 0.14 全部 178 个注册方块**(id 权威来源 `block/Block.php` 的 `Block::init()` 注册表,不要凭 PC 记忆猜——PE 有自己的 id:木台阶 157/158、藤蔓 106、粒子枪 439 等);meta 语义逐条取自 `block/*.php` 的 place()(原木树种=meta&3/轴=0xC、树叶持续位 0x4、楼梯 0=east、门 S/W/N/E、火把 1=east、床头向 0=south、栅栏门 0=west、活板门 0=east 等)
- 邻居感知:栅栏/玻璃板/铁栏杆/墙/藤蔓/红石线/轨道(弯道+斜坡)/双箱 type 由 `makeNeighborLookup` 闭包取邻居计算(区块内数组直查 + 跨区块走 `Level::isChunkLoaded` 守卫,未加载返回 null 不触发生成)
- Java→PE:放置按 `peFromState(stateId, yaw)` 反推(门/床/双植物返回多格);PE 没有的方块按后缀族回退(`_stairs`→圆石楼梯等);`toJava()` 缓存键位拼 `(peId<<10)|(meta<<6)|nbMask`(曾因 id/meta 与 nbKey 位重叠出幽灵 bug)
- 已修的历史错案:106 藤蔓曾被映射成铁门、原木树种/轴位弄反、树叶 meta4 当树种、木台阶变木板

**区块序列化(JavaChunkSerializer)**:
- biome:PE 列 biome(高 8 位 of biomeColors)→ `JavaCodec::PE_BIOMES` 映射 → codec 注册索引;每 section 64 项(4x4x4,x 最快)palette 容器;codec 注册 26 个 1.19.2 biome(客户端按名字取内置草/树叶色)
- 光照:McRegion 存档**不保存光照** → 近似计算 `computeLight()`:skyLight 列遮挡扫描(不透明归 0),blockLight 发光方块 `peLightProps()`(直查 emit 表 + blocks.json emitLight)做全区块 6 向 BFS 衰减;**性能关键:查表必须局部缓存**(曾因每格调用函数 3.2 万次导致 4.8s/区块);**BFS 解索引时 z 掩码是 0x0F 不是 0x7F**(PE 索引 x<<11|z<<7|y,z 只占 4 位——写错会越界写撑爆内存被 OOM 杀且无任何日志)
- block entities:箱子/熔炉/酿造台(Items NBT,物品 id 是字符串资源路径)、刷怪笼、牌子(Text1-4 为 JSON 字符串,PE 已是 JSON 则透传)、头颅
- **`packIndices()` 的 count 参数**:block palette 4096 项、biome 只有 64 项,传错 count 会大量越界读触发 Warning 处理器(表现为 spawn 序列 40+ 秒)

**实体同步(JavaSession::tickPeEntities)**:PE 动物/怪物/掉落物/箭等同步给 Java(spawn 0x00/move 0x29/teleport 0x66/destroy 0x3b);Java eid 直接用 PE 实体 id(与玩家同一 Level 计数器,天然唯一;Java 自己的 drop eid 从 0x200000 起);物品实体必须发 metadata index 8(slot 类型,复用 writeSlot)、FallingSand 发 index 8(optblockid;**0.14 `FallingSand::getBlock()` 返回 int 不是 Block 对象**);只同步已发送区块内的实体;PE 玩家装备每 20 tick 差量同步(entity_equipment 0x53);音效用 named_sound_effect(0x17,字符串路径,绕开 1.19.2 sound_effect 的 varint 注册表 id)

**PE 物品映射(JavaBlockMap::peItemName)**:纯物品 PE_ITEMS 表(256-417)+ 染料 351 按 meta 拆分(**1.14 改名:rose_red→red_dye、cactus_green→green_dye**);名字必须过 items.json 索引校验,不在表里返回 null 由调用方丢弃

**容器交互/经验/效果/天气(第二轮补齐)**:
- Java 右键 PE 容器:block_place(0x31)入口按目标方块分发——58 工作台 / 54、146 箱子(openChest,windowId=3,generic_9x3,内容从 `Level::getTile` 读入)/ 61、62 熔炉;箱子窗口关闭时 `saveChest()` 把 27 格写回 PE tile(`javaToPeItem`:方块走 `peFromState`、纯物品走 `javaNameToPeItem` 反查表)
- 熔炉双向:打开时从 PE Furnace tile 读入 input/fuel/output,tick 熔炼状态每 20 tick 写回 tile(PE 玩家打开同一熔炉可见)
- 经验条:挖矿 addExp(矿 +3 普通 +1,每 20 exp 一级),experience(0x54)
- 药水效果:`Entity::addEffect/removeEffect` 挂钩 → `JavaInterface::onPeEffect`(静态,遍历所有 Java 会话)→ entity_effect(0x69)/remove_entity_effect(0x3c);PE 0.14 效果 id 与 Java 一致直接透传
- 天气:`Level::$raining/$rainTime` 最小实现(checkTime 每 tick 倒计时随机切换,雨 1-2 分钟/晴 3-6 分钟);`setRaining()` 广播 LevelEventPacket 3001/3003 给 PE + `broadcastWeather` 给 Java(game_state_change 0x1d reason 1/2);Java 玩家 startGame 时同步当前天气

**生存均衡(第三轮补齐)**:
- 环境伤害:tickEnvironment 每 10 tick 检测 Java 玩家所在 PE 方块——岩浆 4 点/0.5s、火 1 点/0.5s、仙人掌贴身 1 点/0.5s、溺水(氧气 300 tick,头入水递减,归零后 2 点/s)、窒息(头部在不透明块)
- 怪物敌意:tickMonsterAI 每 20 tick 扫视野内 PE 怪——近战怪(僵尸/蜘蛛/洞穴蜘蛛/末影人/女巫等)2 格内 1s 一次咬人、骷髅 12 格内 2s 一次射箭(2 点)、苦力怕 3 格内 1.5s 引信后走真实 `Explosion::explode()`(破坏 PE 方块 + 伤 PE 玩家 + Java 端爆炸包与伤害)
- 爆炸:`Explosion::explode()` 挂钩 → `JavaInterface::onPeExplosion` → 各会话 explosion 包(0x1b,x/y/z 是 f32)+ 距离伤害(radius*2 半径内线性衰减)
- 掉落物双向:Java 丢物品(Q 键)spawnDrop 同时 `Level::dropItem` 生成 PE 掉落物(PE 玩家可捡);PE 掉落物走近 1.5 格 → javaItemOf 进 Java 背包 + collect(0x65)动画 + PE 侧 close
- 右键交互:block_place 入口拦截门(64/71/193-197,改下半 meta^0x04)/活板门(^0x08)/栅栏门(^0x04)/拉杆/按钮(^0x08)→ PE `Level::setBlock` + 对应 Java 门音效;床/铁砧/附魔台/酿造台/切石机拦截防误放(未实现交互)

**第三批互通(全部完成)**:
- 双箱:openChest 检测 `isPaired()/getPair()` 合并 54 格(menu type 5 generic_9x6;**单箱是 type 2 generic_9x3,不是 0**——0 是 9x1 曾写错),关闭分别写回两个 tile
- PE 实体血量:tickPeEntities 巡检 `getHealth()` 变化 → entity_metadata index 9(type 2 float);死亡:`Entity::kill()` 挂钩 → `JavaInterface::onPeDeath` → Java 端 health=0 触发客户端倒地动画,0.8s 后 destroy(peDeathTimes 流程,destroy 巡检要跳过死亡中的实体)
- 床:夜晚右键 → `Level::setTime(TIME_SUNRISE)` 跳黎明(时间 0x5c 自动双端同步);白天提示
- 按钮:按下 1 秒后自动回弹(pendingButtons 队列)
- 酿造台:windowId=4(menu type 10),5 槽从 PE tile 读入/关闭写回
- 附魔台/铁砧:windowId=5/6(menu type 12/7),临时槽 + 关闭退回背包
- 坐船:use_entity(0x10)interact 目标为 Boat → set_passengers(0x57) + 每 2 tick teleport(0x66)钉在船上;steer_vehicle(0x1f)flags bit1(unmount)= 下船

**第四批(功能补完)**:
- 物品 NBT:`writeSlot` 支持 `$item[2] = ["ench"=>[[javaId,lvl],...], "name"=>...]` → Enchantments(1.19.2 字段名,1.20.5 才改)/display.Name JSON;NBT 跟随 slot 数组自动移动(合并逻辑只看 [0][1] 不受影响)
- 铁砧改名:name_item(0x23)收名字 → 点击输出槽(slot 2)给带 display.Name NBT 的物品;openAnvil 时清 anvilName
- 附魔台附魔(2026-12-12 真实现):enchant_item(0xa)→ 按书架数算三档成本、核心 Enchantment 系统真实抽取、扣等级+青金石,写回 NBT 双端一致;旧 rollEnchantment 写死池子已删
- PE 眼里坐船:SetEntityLinkPacket(from=Java 玩家 peEntityId, to=船, TYPE_RIDE/TYPE_REMOVE)随 mount/dismount 广播
- 拉杆/按钮驱动 PE 红石:interactPeBlock 翻 meta 后用 `$level->getBlock(pos)` 拿定位块调 `Lever::activate()/deactivate()`(Block::get 出来的块没有 level/位置,不能用);按钮再 scheduleUpdate(40)
- Java 攻 PE 怪伤害按手持武器(钻石剑 7/铁 6/石 5/木金 4/斧 3/镐铲 2/空手 1)

**附魔/命名 NBT 双向(细节补齐)**:PE 0.14 附魔 id 与 Java 同编号(0-24,`ENCH_PE_TO_JAVA` 表);`javaItemOf` 读 PE `getNamedTag()` 的 ench/display(ShortTag/StringTag 取值必须 `->getValue()`,对象强转失败)→ Java tag;`javaToPeItem` 反向写 PE NBT(ListTag setTagType TAG_Compound;display.Name 是纯文本非 JSON)。**带 NBT 的物品不参与叠加/拆半**(通用点击合并、addToInventory、右键拆半都有 `isset($current[2])` 保护,否则合并丢附魔);NBT 物品右键整组拿起

### 全量代码审计(2026-11-07,三批子 Agent,问题已全部修复)

三批审计覆盖:①JavaSession(会话层 30 项)②翻译层(JavaBlockMap/JavaChunkSerializer/JavaBinaryStream)③PE 侧挂钩+compat(Level/Entity/Explosion/Weather/shim/BaseClassLoader)。**修掉的关键问题(教训都在这里):**

- **协议级**:①光照数据必须 nibble 打包(每段恒 2048 字节、每字节 2 格、偶格低半字节)——曾按 1 字节 1 格写 4096 字节,客户端光照全错;②light mask/数组段下标:段 0 = section -1,世界段 s 对应 s+1(0=底、1-8=世界、9=顶全亮)——曾直接用世界段号整体下移 16 格;③`named_sound_effect` 的 Effect Position 要 ×8(1.19.2 无 seed 字段,别按新版加);④OptBlockID metadata type 是 12(present bool + varint),13 是 NBT;⑤block_place 的 sequence 要发 ack(0x05),否则客户端回滚预测;⑥帧长度上限 2^21-1(防恶意声明撑爆内存)
- **必炸点**:`new Explosion(...)` 构造器要求 **Position 不是 Vector3**(苦力怕自爆路径必 TypeError,被 try 吞但断后续处理);`Explosion` 挂钩要放 `explodeB()`(TNT 直调 explodeB 不走 explode()),且加一次性标记、放 EntityExplodeEvent 取消判断之后
- **双系统打架**:0.14 有原生 Weather 系统(`WeatherManager` 注册、`weatherEnabled` 门控、雷雨三态)——自建天气计时器会与它并发广播;正确做法:删自建,`Level::isRaining()` 代理 `$this->weather->getWeatherNow()`,Java 端 tickWorld 每 40 tick 轮询变化同步;`Weather::changeWeather` 是公开切换入口
- **容器读写对称性**:`getWindowSlot` 与 `setWindowSlot` 的容器/背包分界必须一致(双箱按 count(chestGrid) 动态分界);open* 系列开头必须 `closeWindow()`(否则旧窗口不写回、carried 丢失);`close()`(断线)要保存打开中的窗口+退回 carried,否则物品丢失/复制
- **PE meta 位**:活板门 0x04=open / 0x08=top(曾翻转错位);0.14 溺水判定 `air <= 0` 边界(先判 `>0` 递减再用 `<0` 判伤害永不触发)
- **缓存键完备性**:邻居敏感且掩码不完备的方块(红石线 up 邻/箱子同朝向判断/轨道斜向/绊线)必须绕过 toJava 缓存,否则不同邻居布局命中同键串状态
- **peLightProps**:水/植物/悬空类(nonSolid 集合)不挡光,否则水下全黑、火把下方全黑光柱
- **生命周期**:drops 5 分钟过期;furnaces 检测方块被挖即清理;冷却表(mobAttackCd/creeperFuse/equipCache)对 closed 实体/离线玩家清理;死亡/下线要 dismount
- **shim/加载器**:Threaded::toArray 必须保留键(removePath 按键 unset,array_values 重排会删错路径);BaseClassLoader 的 prepend 用 `$this->lookup->count()`(loader 自身容器恒空)
- **kill 链**:Entity::kill 挂 Java 死亡动画后应直接清 `$this->effects`(跳过逐效果 remove 通知);Player::kill 不走 parent,PE 玩家死亡要单独挂钩
- **NBT 防丢**:带 NBT(附魔/命名)的物品在全部合并点(addToInventory/窗口点击/右键拆半)不得叠加或拆半

### 尚未完成的兼容验证(2026-11-14)

- **join_game**:`JavaSession::startGame()` 使用 `0x25` 正确(packet-ids.json:play.toClient.login=0x25);`0x26` 是 `map`,不要改成 0x26
- **biome palette 当前策略**:`JavaChunkSerializer::packBiomeSection()` 固定单值 bits=0(取 64 点中最高频 biome),多值 palette 经 vanilla 1.19.2 客户端实测曾触发 `IndexOutOfBoundsException` 与区块丢弃。不要恢复多值 palette,除非重新抓包验证 2、16、17+ 种 biome 的实际 decoder 规则
- **PE 水下玩法待验**:区块中 water state 端到端 dump 验证正确;需要真实 Java 客户端验证氧气条/游泳/潜水.摔伤水缓冲已加,但尚待客户端现场验收
- **兼容修改需重启生效**:Server.php/RakLibInterface.php/QueryRegenerateEvent.php 在 11:10-11:13 更新;若当前服务端进程早于这些源文件,进程内仍是旧代码,必须按操作纪律重启后再验证
- **启动配置**:`start-mac.command` 正常启动不设置 `GENISYS_NO_LIGHT`、`GENISYS_NO_BIOME`、`GENISYS_JAVA_DEBUG` 或 `GENISYS_JAVA_DUMP`;需要排查时仅临时在单次启动环境里设置,避免永久关闭光照/biome或刷包日志

**排查工具**:环境变量 `GENISYS_NO_LIGHT=1`(关光照计算)/`GENISYS_NO_BIOME=1`(全 plains)二分定位区块问题;离线自测 `/tmp/test-blockmap.php`、`/tmp/test-blockmap-extra.php`(stub Server,1333 项断言);协议回归 `tools-port/test-java-play-client.php 25565`(期望 join=true chunks=9 PLAY TEST PASSED)

**调试教训**:"服务端无声死亡"多半是假象——多个残留进程抢端口 + `pgrep -f PocketMine` 计数为 0 的误判;先 `lsof -iTCP:25565 -iUDP:27558` 看真实持有者,再决定杀谁;"can't bind" 日志只说明该轮进程的 Java 监听失败,不代表进程退出

### 操作纪律(用户明确要求)

- **重启服务端/Java 客户端的标准流程(无需提前向用户确认)**:①杀掉所有旧进程(服务端进程名显示 "Genisys 1.1dev",`pgrep -f PocketMine` 匹配不到,用 `ps aux | grep -E "PocketMine|Genisys"` + `lsof -i端口` 找齐);②服务端用 `open -a Terminal start-mac.command` **弹出终端显示启动**(用户要看得到运行中的服务端窗口),不要用 nohup 丢后台;③Java 客户端用 `open -a Terminal /tmp/start-mc-1192.sh` 启动(Java 21 + `-XstartOnFirstThread`,1.19.2 无 quickPlay 参数)。**PCL.Swift 是 GUI 应用,无法通过命令行自动点击"启动"按钮**;若需用 PCL.Swift 测试,需用户手动点击或授予辅助功能权限。
- 端口:PE 27557(server.properties)、Java 25565

### 其它

- 代码原本是 PHP 7.0 时代风格:tab 缩进、LGPL 头注释;新增兼容层沿用同风格
- 命名空间 ↔ 目录严格映射:`pocketmine\` ↔ `src/pocketmine/`,`raklib\` ↔ `src/raklib/`,`synapse\` ↔ `src/synapse/`
- 服务端运行时在 cwd 生成/读取 `server.properties`、`worlds/`、`plugins/`、`server.log`、`crashdumps/`
- 与用户交流使用中文;思考链(内部推理)也必须用中文,这是用户的明确要求
