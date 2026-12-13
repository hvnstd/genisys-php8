# tools-port/ — 开发与回归工具

## 离线回归测试（无外部依赖，失败退出码非零）

`bash tests/ci.sh` 会一键跑全部五件（lint 之后、smoke 之前），GitHub Actions 也跑同一套。单独跑：`php tools-port/test-*.php`。

| 脚本 | 覆盖 |
|---|---|
| test-java-codec.php | Java 协议编解码（VarInt/NBT/帧压缩拆分等） |
| test-java-framing-audit.php | Java 帧格式审计 + socket/生命周期源码检查 |
| test-java-chunk-single-value.php | Java 区块序列化（single-value palette/空 section 边界） |
| test-java-entity-map.php | 实体类键映射与 PE NETWORK_ID 兜底一致性 |
| test-known-bugs.php | 已知 bug 回归（metadata DATA_TYPE_LONG、CraftingData 行优先） |
| test-config-corrupt.php | 损坏配置备份（polyfill 顶层标量/数字键数组判损坏、合法配置不误伤） |
| test-deep-audit-craft.php | 合成/容器深审计回归（双箱 viewer、实体存储锁、carrier、酿造槽位、附魔/铁砧整组、窗口复查） |
| test-protocol-bughunt.php | 协议/事务 bug 回归（功能方块输出复制、关窗蒸发、NBT 合并、容器锁、NBT 畸形包） |
| test-deep-audit-entities.php | 实体/红石/载体深审回归（袭击状态机、蜂箱/砂轮、台阶载体、观察者/比较器/标靶、刷怪维度、AI 状态清理） |
| test-deep-audit-dimensions.php | 维度/伤害深审计回归（跨维度过滤、末地战斗状态持久化、死亡掉落/无敌帧、盔甲/EPF/吸收、维度与出生点持久化） |

新增离线测试时：文件名用 `test-*.php`、失败必须 `exit(1)`，并同步加进 `tests/ci.sh` 的 `OFFLINE_TESTS` 与 `.github/workflows/ci.yml`。

## 在线客户端测试（需要先启动服务端）

模拟真实客户端连本地服务端，默认端口 25565，可传参改端口。CI 不跑（需要真线程运行时）。

| 脚本 | 用途 |
|---|---|
| test-java-status-client.php | Java handshake(next=1) + status 请求，验 JSON 响应 |
| test-java-login-client.php | Java 登录链路（handshake → login → play 初始包） |
| test-java-play-client.php | Java 进服后 play 阶段行为 |
| test-java-strict-join.php | 严格进服校验（包序/必填包完整性） |
| java-ping-test.php | 轻量 Java status ping（socket 版） |
| ping-test.php | MCPE unconnected ping（UDP 27557），验 MOTD 响应 |
| maicraft-test/run.mjs | 用 maicraft（MCP）作客户端验真实登录链路（Windows 路径写死，本机专用） |

## 辅助工具

| 脚本 | 用途 |
|---|---|
| gen-java-protocol-ref.php | 从 minecraft-data 1.19.2 protocol.json 生成人类可读包定义参考 |
| java-codec-dump.php | 输出 JavaCodec::build() 的原始网络 NBT（调试） |
| lint-dir.php | 递归 lint 任意目录的 PHP 文件（`php tools-port/lint-dir.php <dir>`） |

## archive/

PHP 8 移植期的一次性批量改写/扫描脚本，已跑完、不要重跑，见 [archive/README.md](archive/README.md)。
