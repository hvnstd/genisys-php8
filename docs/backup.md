# 世界备份

## 命令（控制台 / OP，权限 `pocketmine.command.backup`）

- `/backup create [标签]` — 立即备份。带标签的备份受保护，不会被轮换删除。
- `/backup list` — 列出备份（新到旧）。
- `/backup restore <名字>` — 校验后登记恢复，**重启服务器时生效**（加载世界之前应用）。
- `/backup cancel-restore` — 取消待恢复。

## 配置（pocketmine.yml）

```yaml
backup:
 directory: backups        # 相对数据目录，或绝对路径
 interval-minutes: 0       # 定时备份间隔（分钟），0 = 只手动
 keep: 7                   # 未受保护备份保留份数
```

## 机制

- 备份内容：`worlds/`（全部世界，含 region 文件与 level.dat）+ `players/`（含 Java 玩家 JSON）。
- 一致性：拷贝前先落盘（在线玩家数据、容器标脏、全部世界强制保存），拷贝在主线程同步完成，期间 tick 停顿。世界很大时建议低峰定时备份。
- 去重：与上一份备份 size+mtime 相同的文件用硬链接（同文件系统），近乎增量成本；跨文件系统自动回退为拷贝。
- 每份备份带 `backup-manifest.json`（文件清单+大小），恢复前逐文件校验，损坏的备份拒绝登记恢复。
- 恢复应用前，当前 `worlds/`+`players/` 整体保留为 `pre-restore-<时间>` 备份，恢复错了可以再恢复回来。
- 停服手动恢复：停服后把备份目录里的 `worlds/`、`players/` 拷回数据目录覆盖即可（或写 `backups/.restore-pending` 文件，内容为备份名，启动时自动应用）。
