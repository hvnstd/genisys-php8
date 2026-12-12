# Java 玩家内置命令可用矩阵

Java 发送者经 `JavaCommandSender` 适配器暴露与 PE `Player` 同名同语义的玩家面
(位置/世界/模式/血量/背包/效果/经验/出生点),命令目标解析走
`VanillaCommand::resolvePlayerTarget`(先 PE 玩家,再 Java 在线会话),
权限节点与 PE 一致(`isOp` 查 ops 表,op/deop 后重算权限立即生效)。

## 自目标可用(此前不可用,本次修通)

| 命令 | 说明 |
|---|---|
| `gamemode <模式> [自己]` | game_state_change+abilities 同步,持久化;旁观模式不接受(无 PE 对应) |
| `tp <坐标…>` / `tp <玩家>` / `tp <a> <b>` | 双端互传均可;PE 传到 Java 目标已做 Vector3 转换 |
| `kill [自己]` | 直达死亡不触发图腾;PE 目标仍走 EntityDamageEvent |
| `give <自己> <物品>` | PE 物品转 Java 真身入包,无对应物报错不蒸发 |
| `effect <自己> …` | 效果表+entity_effect 同步;瞬间治疗/伤害直接结算 |
| `enchant <自己> …` | 附手持物品,双端 NBT 一致 |
| `xp <值> <自己>` | 含 L 等级后缀(20 exp=1 级) |
| `spawnpoint [自己] [坐标]` | 个人出生点持久化,respawn 优先 |
| `setworldspawn` / `setblock ~ ~ ~` / `summon ~` / `fill` / `particle` / `seed` / `time query` / `weather` / `chunkinfo` / `cave getmypos` | 位置/世界取 Java 会话 |
| `tell` / `me` / `say` / `list` | list 含 Java 玩家 |
| `kick` / `ban` / `banip` / `banipbyname` / `op` / `deop`(目标为 Java 玩家) | 按名解析命中 Java 会话 |

`clear` 命令在本分支基线尚不存在;会话层已备 `clearInventory(id, meta, maxCount)`
(maxCount=0 只计数)与适配器直通,ClearCommand 落地时自目标直接可用。

## 与发送者无关、本来就可用

help、version、plugins、list、status、time set/add/start/stop、difficulty、
defaultgamemode、save/save-on/save-off、stop、reload、whitelist、banlist、
pardon/pardon-ip、timings、gc、dumpmemory、loadplugin、extractplugin/phar、
makeplugin/makeserver、lvdat。

## 仍不可用 / 降级(如实)

- `biome`:依赖 PE 选区工具(selectedPos),Java 无选区交互。
- `bancidbyname` / `pardon-cid`:Java 客户端无 PE clientId。
- 插件命令若直接 `instanceof Player` 判断发送者,Java 发送者仍不命中
  (适配器不是 Player 子类);插件应改判 CommandSender 能力或名字解析。
- 效果为命令面存储+客户端同步,速度/力量等战斗数值未接入 Java 伤害管线。
