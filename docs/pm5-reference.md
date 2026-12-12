# pm5/ 参考树（已移除，2026-12-12）

本仓库曾在根目录放一棵 `pm5/` 目录：PocketMine-MP 5 的完整源码快照（1828 个文件、约 12 MB），作为移植与设计对照的参考树。它已于 2026-12-12 仓库瘦身时删除，本文记录它的来历与重新获取方法，避免日后需要对照时无从下手。

## 它是什么

- **上游**：[pmmp/PocketMine-MP](https://github.com/pmmp/PocketMine-MP)（PocketMine-MP 5 系列，现代基岩版服务端）。
- **版本**：快照内 `src/VersionInfo.php` 写明 `BASE_VERSION = "5.44.4"`、`IS_DEVELOPMENT_BUILD = true`、`BUILD_CHANNEL = "stable"`，即 5.44.4 的开发构建（非正式发布版）。
- **目标基岩版本**：1.26.30 一代（2026-12-12 深挖确认；快照内协议代码已拆到独立的 bedrock-protocol 包，仓内无单一常量可直接引用，此数字来自当时的对照记录）。
- **状态**：无 `vendor/`，且要求 PHP ^8.1 64 位 + pmmpthread、leveldb、chunkutils2 等约 24 项扩展，在本仓库环境里跑不起来；它从未参与构建或运行，纯粹是读代码用的对照物。
- **入仓方式**：随仓库初始导入提交（`d1f86aa` Import Genisys 0.14x）一并进来，此后未再更新。

## 为什么删

- 活代码（`src/`、`tools-port/`、`tests/`）对 `pm5/` **零引用**：删除前全仓 grep 确认，只有 `README.md` 与 `tests/ci.sh` 的注释提到它（已同步更新）。
- 它占仓库体积的大头，且与 `src/` 同为 `pocketmine\` 命名空间，容易让搜索、lint 与新读者误判哪棵是活代码。
- 参考价值不依赖本地副本：上游公开可获取（见下），本地留一份过时快照反而会误导对照结论。

## 如何重新获取

需要对照时从上游拉取，不要再整棵塞回仓库；建议 clone 到仓库外的临时目录：

```bash
git clone https://github.com/pmmp/PocketMine-MP.git /tmp/PocketMine-MP
cd /tmp/PocketMine-MP
git checkout 5.44.4   # 若该 tag 存在；开发构建可能无对应 tag，则按日期取 5.x 分支提交
```

注意：原快照是 5.44.4 的**开发构建**，上游未必有同名 tag；若 checkout 失败，用 `git log --oneline --all -- src/VersionInfo.php` 找 `BASE_VERSION` 变为 5.44.4 前后的提交即可复现近似快照。对照目的下，取当前 5.x 最新版通常也够用——本项目借鉴的是设计思路而非逐行代码。

## 哪些设计已被借鉴

- **运行时路线**：`bin/php/` 采用 PM5 官方构建的 PHP 8.5 ZTS + pmmpthread 6.3，兼容层 `src/pocketmine/compat/pmmpthread-adapter.php` 按 PM5 的线程模型桥接旧 pthreads API。
- **WIP 方块/runtime-data 类**：2026-12-12 的 WIP 提交曾新增 16 个 PM5 风格类（如 `BlockTypeIds` 常量表），是照 PM5 的类名/ID 体系试探移植；审计结论为方向性错误（0.14 的 id+meta 世界装不下 PM5 的 runtime id 体系），这些类基本未被引用，去留另行处理。
- **内容回移植的载体思路**：第一批回移植（混凝土载体、下界合金 canonical ID、实体类键映射）借鉴的是 PM5「服务端内容集为 canonical、客户端表示可降级」的分层思想，但实现全部按 0.14 的 id+meta 约束自写，未抄 PM5 代码。
- **性能参考**：Java 区块缓存+异步序列化、tick 预算化等方向源自对 PM5 性能设计的对照评估，同样为思路借鉴。

一句话：pm5 是老师，不是地基。需要时去上游请，不要养在仓库里。
