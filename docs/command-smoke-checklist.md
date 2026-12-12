# 命令与插件 API 冒烟清单

基线：`integration/repo-opt` + `fix/base-commands`。逐项在控制台、PE 玩家（op 与非 op 各一）、Java 玩家三种发送者下验证；打勾前记录实际输出，不要只看「没报错」。

## 已知限制（先读）

- **Java 发送者不是 `Player` 对象**（`JavaCommandSender` 只做权限/消息适配）：以自己为目标的命令（`gamemode` 不带玩家、`tp x y z`、`kill` 不带玩家、`spawnpoint`、`weather <type>` 玩家形式、`clear` 不带玩家）对 Java 玩家不可用或走控制台分支；带目标玩家名的形式可用。给 Java 玩家做自目标命令需要会话层抽象，属后续批次。
- **没有表单 API**：仓内无 ModalForm/SimpleForm/CustomForm 类与表单包，插件不能发表单；需要表单的插件直接不兼容，不要假装可用。
- 鉴权不做（项目决定）：op 由 `ops.txt` 按名字判定，命令权限只区分 op/非 op 与显式授予的权限节点。

## 内置命令逐个核对

| 命令 | 控制台 | PE op | PE 非 op | 冒烟动作与期望 |
|---|---|---|---|---|
| help / ? | ✓ | ✓ | ✓ | `help`、`help 2`、`help give`；只列有权限的命令 |
| give | ✓ | ✓ | ✗ | `give <玩家> 276 1`、`give <玩家> diamond_sword`、数量 0/负数应报 usage、背包满溢出掉地上 |
| clear | 需给玩家 | ✓ | ✗ | `clear`、`clear <玩家>`、`clear <玩家> 276`、`clear <玩家> 276 -1 0` 只计数不清 |
| gamemode / gm | 需给玩家 | ✓ | ✗ | `gamemode 1`、`gamemode creative <玩家>`、未知模式报错 |
| defaultgamemode | ✓ | ✓ | ✗ | 改后新玩家进服模式正确 |
| tp | 需给玩家 | ✓ | ✗ | `tp <玩家>`、`tp <a> <b>`、`tp x y z`、`tp <玩家> x y z`、`tp x y z yaw pitch`、`tp ~ ~5 ~` |
| time | ✓ | ✓ | ✗ | `time set day/night/6000`、`time add 1000`、`time stop/start`、`time query` |
| weather | `weather <世界> <类型> [秒]` | `weather <类型> [秒]` | ✗ | 控制台第三参时长生效（曾误读第二参）；负时长按 0 |
| kill / suicide | 需给玩家 | ✓ | 仅自杀 | `kill`、`kill <玩家>`（非 op 杀别人应拒） |
| effect | ✓ | ✓ | ✗ | `effect <玩家> speed 60 1`、`effect <玩家> clear`、时长 0 移除、负数钳制 |
| enchant | ✓ | ✓ | ✗ | 手持物品 `enchant <玩家> 16 5`；空手报错；等级钳 1–255 |
| xp | ✓ | ✓ | ✗ | `xp 100 <玩家>`、`xp 5L <玩家>`（注意参数顺序是数量在前） |
| seed | ✓ | ✓ | ✗ | 输出当前/默认世界种子 |
| say / broadcast | ✓ | ✓ | ✗ | 全服公告格式 |
| me | ✓ | ✓ | ✓ | 动作消息 |
| tell / msg / w | ✓ | ✓ | ✓ | 私聊双向格式；给自己发应拒 |
| list | ✓ | ✓ | ✗（OP 权限） | 在线人数与名单 |
| stop | ✓ | ✓ | ✗ | `stop`、`stop 理由文字`、`stop force`（重启）、`stop force 理由` |
| save-all / save-on / save-off | ✓ | ✓ | ✗ | 保存玩家+世界；开关自动保存 |
| kick | ✓ | ✓ | ✗ | `kick <玩家> 理由` |
| ban / pardon | ✓ | ✓ | ✗ | `ban <玩家> 理由` 永久；`ban <玩家> 理由 7` 封 7 天（末尾数字=天数）；`pardon <玩家>` |
| ban-ip / pardon-ip / bancid 等 | ✓ | ✓ | ✗ | IP/CID 封禁与解封 |
| banlist | ✓ | ✓ | ✗ | `banlist`（默认 players）、`banlist ips`、`banlist cids` |
| op / deop | ✓ | ✓ | ✗ | 离线玩家也可；在线玩家收到提示 |
| whitelist / wl | ✓ | ✓ | ✗ | `whitelist on/off/list/reload/add <玩家>/remove <玩家>`；只授予 `whitelist.enable` 的非 op 能 `on` 不能 `off` |
| difficulty | ✓ | ✓ | ✗ | `difficulty 2` / `difficulty hard`；hardcore 强制 3 |
| spawnpoint | 需给玩家+坐标 | ✓ | ✗ | `spawnpoint`、`spawnpoint <玩家> x y z` |
| setworldspawn / setspawn | 需给坐标 | ✓ | ✗ | 无参用当前位置；三参坐标 |
| summon | 需给坐标 | ✓ | ✗ | `summon Zombie`、`summon Zombie x y z`、`summon Zombie ~ ~ ~` |
| setblock | ✓ | ✓ | ✗ | `setblock x y z 1`、相对坐标、y 越界报错、meta 钳 0–15 |
| fill | ✓ | ✓ | ✗ | 小体积填充；体积 >32768 应拒绝不卡服；y 钳 0–127 |
| particle | ✓ | ✓ | ✗ | 粒子生成 |
| biome / cave / chunkinfo / lvdat | 视命令 | ✓ | ✗ | 调试类命令不崩 |
| version / ver | ✓ | ✓ | ✓ | 无参版本信息；`version <插件名>` |
| plugins / pl | ✓ | ✓ | ✗ | 插件列表与启停颜色 |
| reload | ✓ | ✓ | ✗ | 重载后命令表/插件恢复（注意：reload 本身风险高，冒烟时单独测） |
| timings / status / gc / dumpmemory | ✓ | ✓ | ✗ | 性能信息输出不崩 |
| loadplugin / makeplugin / extractplugin / extractphar / ms | ✓ | ✓ | ✗ | 插件工具链；`ms` 打包 phar |

选择器（`settings.advanced-command-selector` 开启时）：`@a`/`@r`/`@p` 在任意参数位展开；`@p` 找 5 格内最近玩家（不含自己），无则报错。

## 权限基底

- 每个命令的权限节点都应在 `DefaultPermissions::registerCorePermissions()` 注册（曾缺 `ban.list`、`difficulty`，已补；`clear`/`clear.other` 新增注册）。
- 分号权限是「任一满足」（`Command::testPermissionSilent`），子权限在 execute 内再查（如 `kill.other`、`effect.other`、`whitelist.*`、`time.*`、`clear.other`）。
- 非 op 默认可用：help、me、tell、version、kill 自杀。其余默认 OP。

## 事件系统

- `registerEvents`：public 非 static 方法、单参数、参数类型为 Event 子类（含 nullable/union）自动注册；`@priority`、`@ignoreCancelled` 注解生效；非 Event 参数静默跳过，交集类型/未知类给警告。
- `HandlerList`：优先级槽 LOWEST→MONITOR 顺序、重复注册抛异常、`unregisterAll(Plugin|Listener)` 按插件/监听器注销、bake 缓存失效正确。
- 冒烟：写一个测试插件注册 PlayerJoin/BlockBreak/PlayerChat 事件，验证优先级顺序、取消事件生效、插件 disable 后监听器被注销。

## 插件 API 常用面

- 调度器：`scheduleTask/Delayed/Repeating/DelayedRepeating`，delay≤0 立即、period<1 钳 1；插件 disable 时其 PluginTask 被取消；禁用状态注册任务抛 PluginException。CallbackTask 可用但已弃用风格。
- 配置：`Config` get/set/getNested/setNested/exists/remove/setAll/save/reload；嵌套缓存随 set/remove/setAll/setPath 失效（曾有陈旧缓存 bug，已修）；reload 只加载一次（曾双重 load，已修）。
- PluginBase：onLoad/onEnable/onDisable、getConfig/saveDefaultConfig/reloadConfig、getResource/saveResource、getCommand/onCommand。
- 表单：不存在（见已知限制）。
