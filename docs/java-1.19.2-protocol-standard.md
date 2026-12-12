# Genisys Java 1.19.2 Protocol Standard

> 本文件定义 Genisys Java 兼容层必须严格遵守的 1.19.2 (protocol 760) 协议规范。
> 任何偏离本标准的实现都视为 bug，需记录在 `protocol-deviations.md` 中。

---

## 1. 版本与协议号

| 字段 | 值 |
|------|-----|
| Minecraft 版本 | 1.19.2 |
| Protocol 版本号 | 760 |
| Major Version | 1.19 |

---

## 2. 包 ID 映射（play 状态，已通过 packet-ids.json 校验）

### 2.1 Clientbound (S→C)

| 包 ID (hex) | 包名 | 备注 |
|-------------|------|------|
| 0x00 | spawn_entity | |
| 0x02 | named_entity_spawn | |
| 0x03 | animation | 实体动画（挥臂等）|
| 0x05 | acknowledge_player_digging | |
| 0x09 | block_change | |
| 0x0b | difficulty | |
| 0x0f | declare_commands | ⚠️ 1.19.2 中 ID 是 0x0f，不是 0x6a |
| 0x11 | window_items | |
| 0x13 | set_slot | |
| 0x17 | named_sound_effect | |
| 0x19 | kick_disconnect | |
| 0x1f | initialize_world_border | |
| 0x20 | keep_alive | |
| 0x21 | map_chunk | |
| 0x25 | login (Join Game) | |
| 0x31 | abilities | |
| 0x37 | player_info | |
| 0x39 | position (Player Position And Look) | ⚠️ 不是 0x37 |
| 0x3b | entity_destroy | |
| 0x3e | respawn | |
| 0x42 | server_data | |
| 0x4b | update_view_position | |
| 0x4c | update_view_distance | |
| 0x4d | spawn_position | |
| 0x4e | should_display_chat_preview | |
| 0x50 | entity_metadata | |
| 0x55 | update_health | |
| 0x5c | update_time | |
| 0x62 | system_chat | |
| 0x6a | declare_recipes | |
| 0x6b | tags | |

### 2.2 Serverbound (C→S)

| 包 ID (hex) | 包名 | 状态 |
|-------------|------|------|
| 0x00 | teleport_confirm | ✅ 已实现 |
| 0x03 | message_acknowledgement | ✅ 已实现 |
| 0x04 | chat_command | ✅ 已实现（完整字段消费） |
| 0x05 | chat_message | ✅ 已实现（完整字段消费） |
| 0x07 | client_command | ✅ 已实现 |
| 0x08 | settings | ✅ 已实现 |
| 0x09 | tab_complete | ✅ 已实现 |
| 0x0a | enchant_item | ✅ 已实现 |
| 0x0b | window_click | ✅ 已实现 |
| 0x0c | close_window | ✅ 已实现 |
| 0x0d | custom_payload | ✅ 已实现 |
| 0x10 | use_entity | ✅ 已实现 |
| 0x12 | keep_alive | ✅ 已实现 |
| 0x14 | position | ✅ 已实现 |
| 0x15 | position_look | ✅ 已实现 |
| 0x16 | look | ✅ 已实现 |
| 0x17 | flying | ✅ 已实现 |
| 0x18 | vehicle_move | ⚠️ 已占位 |
| 0x19 | steer_boat | ⚠️ 已占位 |
| 0x1a | pick_item | ✅ 已实现 |
| 0x1c | abilities | ✅ 已实现 |
| 0x1d | block_dig | ✅ 已实现 |
| 0x1e | entity_action | ✅ 已实现 |
| 0x1f | steer_vehicle | ✅ 已实现 |
| 0x21 | recipe_book | ✅ 已实现 |
| 0x26 | select_trade | ✅ 已实现 |
| 0x27 | set_beacon_effect | ✅ 已实现 |
| 0x28 | held_item_slot | ✅ 已实现 |
| 0x2b | set_creative_slot | ✅ 已实现 |
| 0x2e | update_sign | ✅ 已实现 |
| 0x2f | arm_animation | ✅ 已实现 |

---

## 3. 关键包格式规范

### 3.1 Login Success (0x02, login→client)

**必须严格按此顺序写入：**

```
UUID (16 bytes, binary)
Username (String)
Properties count (VarInt) — 离线模式为 0
[per property: Name(String) + Value(String) + Signature(Optional String)]
```

> ⚠️ `strictErrorHandling` 是 1.19.3 (protocol 761) 才引入的字段，1.19.2 (760) **没有**。
> 多写这 1 字节会导致客户端报 "found 1 bytes extra whilst reading packet 2" 直接断开。当前实现不写它。

### 3.2 Join Game / Login (0x25, play→client)

**字段顺序（严格）：**

```
Entity ID (Int)
Hardcore (Boolean)
Gamemode (UByte)
Previous Gamemode (Byte)
World Names count (VarInt) — 1.19.2 新增，必须 ≥ 1
World Name (String) — "minecraft:overworld"
Registry Codec (NBT compound) — 必须包含:
  - minecraft:dimension_type
  - minecraft:worldgen/biome  
  - minecraft:chat_type
Dimension Type (String) — "minecraft:overworld"
Dimension Name (String) — "minecraft:overworld"
Hashed Seed (Long)
Max Players (VarInt)
View Distance (VarInt)
Simulation Distance (VarInt)
Reduced Debug Info (Boolean)
Enable Respawn Screen (Boolean)
Is Debug World (Boolean)
Is Flat (Boolean)
No Death Location (Boolean) — 1.19.2 新增
```

### 3.3 Respawn (0x3e, play→client)

**字段顺序（严格）：**

```
Dimension ID (VarInt) — 0 = overworld
Dimension Name (String) — "minecraft:overworld"
Hashed Seed (Long)
Gamemode (UByte)
Previous Gamemode (Byte)
Is Debug (Boolean)
Is Flat (Boolean)
Copy Metadata (Boolean)
No Death Location (Boolean)
```

> ⚠️ 旧版用 `writeString("minecraft:overworld")` 写 dimension 是错误的，1.19.2 必须用 `writeVarInt(0)`。

### 3.4 Player Position And Look (0x39, play→client)

```
X (Double)
Y (Double)
Z (Double)
Yaw (Float)
Pitch (Float)
Flags (Byte) — 0 = 全绝对坐标
Teleport ID (VarInt)
Dismount Vehicle (Boolean)
```

> ⚠️ 包 ID 是 **0x39**，不是 0x37（0x37 是 player_info）。

### 3.5 Map Chunk (0x21, play→client)

**1.19.2 格式（严格）：**

```
Chunk X (Int)
Chunk Z (Int)
Heightmaps (NBT compound):
  MOTION_BLOCKING (Long Array, 32 longs: 256 列 × 8 bit 打包, 8 列/long)
  WORLD_SURFACE (同上)
Chunk Data length + data (VarInt + Byte Array):
  — 每个 Section (16×16×16) 按 y=0..7 顺序:
    Block Count (Short)
    — Palette container (block states):
      Single value (1 unique state):
        Bits Per Entry (UByte) = 0
        Paletted Entry (VarInt)
        Data Array Length (VarInt) = 0 — 零长 long 数组的长度前缀, 必须写
      Multiple values:
        Bits Per Entry (UByte)
        Palette length (VarInt)
        Palette entries (VarInt[])
        Data Array (packed indices)
    — Biome container (64 entries, per-section):
      Single biome:
        Bits Per Entry (UByte) = 0
        Biome ID (VarInt)
        Data Array Length (VarInt) = 0 — 同上, 必须写
      Multiple biomes:
        Bits Per Entry (UByte, 1-6)
        Palette entries
        Data Array (packed indices, 64 items)
Block Entities count + array (VarInt + NBT[])
Trust Edges (Boolean)
Sky Light Mask (Long Array, VarInt count)
Block Light Mask (Long Array, VarInt count)
Empty Sky Light Mask (Long Array, VarInt count)
Empty Block Light Mask (Long Array, VarInt count)
Sky Light (per-section array, VarInt count + Byte Array[])
Block Light (per-section array, VarInt count + Byte Array[])
```

> ⚠️ **Single Value 容器仍有 Data Array 长度字段 (VarInt 0)**。少写这个 VarInt 会使客户端
> 从 section 开始错位 → IndexOutOfBoundsException、区块丢弃、玩家掉虚空 (实测教训)。
> 不要与 1.21.5+ 的 trailing padding 混淆, 760 没有那个 padding, 但长度前缀一直都在。
> 影响范围：`JavaChunkSerializer::serialize()` 和 `JavaChunkSerializer::serializeEmpty()`。

### 3.6 Chat Message (0x05, C→S)

**完整字段（必须全部消费）：**

```
Message (String)
Timestamp (Long)
Salt (Long)
Signature Length (VarInt) + Signature Bytes
Signed Preview (Boolean)
Previous Messages (VarInt count):
  Sender UUID (UUID)
  Signature Length (VarInt) + Signature Bytes
Last Rejected Message (Boolean + optional):
  Sender UUID (UUID)
  Signature Length (VarInt) + Signature Bytes
```

> ⚠️ 只读 Message 不消费后续字段会导致后续包解析错位。

### 3.7 Chat Command (0x04, C→S)

**完整字段（必须全部消费）：**

```
Command (String)
Timestamp (Long)
Salt (Long)
Argument Signatures (VarInt count):
  Argument Name (String)
  Signature Length (VarInt) + Signature Bytes
Signed Preview (Boolean)
Previous Messages (同 chat_message)
Last Rejected Message (同 chat_message)
```

### 3.8 Animation (0x03, S→C)

```
Entity ID (VarInt)
Animation ID (UByte):
  0 = Swing main arm
  1 = Take damage
  2 = Leave bed
  3 = Swing offhand
  4 = Crit effect
  5 = Magic critical effect
```

### 3.9 Server Data (0x42, S→C)

```
Has MOTD (Boolean)
MOTD (String, JSON chat component)
Has Icon (Boolean)
Enforces Secure Chat (Boolean) — 1.19+ 新增
```

### 3.10 Should Display Chat Preview (0x4e, S→C)

```
Should Display (Boolean)
```

> ⚠️ 1.19+ 新增。离线模式必须发送 `false`，否则客户端显示 "Chat is out of date" 黄色警告。

---

## 4. 帧编码规范

### 4.1 未压缩帧

```
Frame Length (VarInt)
Packet ID (VarInt) + Payload
```

### 4.2 压缩帧（Set Compression 后）

```
Frame Length (VarInt)
Data Length (VarInt)
Zlib(Packet ID + Payload)  — RFC1950 (Java Deflater 默认格式)
```

> ⚠️ `zlib_encode()` 使用 `ZLIB_ENCODING_DEFLATE` 即 RFC1950，不是 raw deflate。
> Data Length 为 0 表示本帧未压缩（小包在阈值以下）。

### 4.3 Set Compression (0x03, login→client)

客户端收到此包后，后续所有帧必须按压缩规则编码。
服务端收到此包时（`JavaFrameDecoder::decodeFrame`），必须立即切换阈值。

---

## 5. 实体元数据 (Entity Metadata)

Java 1.19.2 实体元数据格式：

```
Entity ID (VarInt)
Metadata Items (无 count 前缀, 以 0xFF 字节结束):
  Index (UByte)
  Type (VarInt, 使用以下映射):
    0 = Byte
    1 = VarInt
    2 = Float
    3 = String
    4 = Chat (JSON String)
    5 = OptChat (Optional Chat)
    6 = Slot (Item Stack)
    7 = Boolean
    8 = Rotations (3× Float)
    9 = OptPosition (Optional Position)
    10 = OptVarInt
    11 = OptUUID (Optional UUID)
    12 = OptBlockID (Boolean + 可选 VarInt)
    13 = NBT
    18 = Pose (VarInt: standing=0, sneaking=5, ...)
  Value (根据类型)
0xFF (结束标记)
```

**JavaSession 必须发送的实体元数据项：**

| 实体类型 | Index | 字段 | 说明 |
|---------|-------|------|------|
| 所有实体 | 0 | Byte | Flags（on_fire/sneaking/sprinting等）|
| 玩家 | 6 | Pose | 姿态（standing=0/sneaking=5）|
| 生物 | 9 | Float | 健康值/生命值 |
| 物品实体 | 8 | Slot | 物品堆栈 |
| 玩家 | 15 | Float | 吸收心（图腾触发时发, 到期清除待真机验证）|

---

## 6. 区块光照格式 (1.19.2)

- Light section 数量 = block sections + 2 = 10
- Sky Light Mask / Block Light Mask: BitSet 格式 (VarInt long 数 + longs), 本实现 10 个 light section 用 1 个 long 的低 10 位表示
- 每个 section 的 skyLight / blockLight: 2048 bytes (128 列 × 16 层)
- `emptySkyLightMask` 和 `emptyBlockLightMask` 表示哪些 section 为空（客户端跳过解析）
- 空区块的 skyLight 用 `0xFF` 填充 2048 bytes

---

## 7. 生物群系 Codec 要求

Registry codec 必须包含以下三个注册表：

1. **minecraft:dimension_type** — 必须包含 overworld，含 1.18.2+ 新增字段：
   - `monster_spawn_light_level` (uniform range)
   - `monster_spawn_block_light_limit`
   - `piglin_safe`, `bed_works`, `respawn_anchor_works`
   - `has_raids`, `logical_height`, `min_y`, `height`
   - `infiniburn`, `effects`

2. **minecraft:worldgen/biome** — 所有群系定义，每个含：
   - `precipitation`, `temperature`, `downfall`
   - `temperature_modifier` (可选)
   - 各种方块/植被/生物生成参数

3. **minecraft:chat_type** — 至少包含 `minecraft:text` (id=0)

---

## 8. Declare Commands (0x0f) 最小合法树

空命令表会导致客户端 Brigadier `IndexOutOfBoundsException` 直接断开。

**最小合法格式：**

```
Node Count (VarInt) = 1
Node 0 (Root):
  Flags (Byte) = 0x00 (root, 无类型, 无子节点, 无 redirect 位)
  Children Count (VarInt) = 0
  (Redirect Node Index 仅在 flags 的 redirect 位 0x08 置位时才写, 本实现不写)
Root Index (VarInt) = 0
```

---

## 9. 已知非标准实现（需逐步修复）

### 9.1 已修复

| 问题 | 修复日期 | 修复内容 |
|------|---------|---------|
| duplicate case 0x23 | 2026-11-07 | 改为 case 0x2f arm_animation + 新增缺失 handlers |
| respawn 包字段错误 | 2026-11-07 | 改用 VarInt dimension + 补全 9 字段 |
| chunk 单值容器缺长度前缀 | 2026-11-14 | 补 Data Array Length VarInt(0), 见 3.5 |
| chat_message 字段未消费 | 2026-11-07 | 读完所有签名/时间戳字段 |
| chat_command 字段未消费 | 2026-11-07 | 同上 |
| Login Success 多写 strictErrorHandling | 2026-12-12 文档修正 | 该字段 761 才有, 760 不写; 旧文档写反了 |
| 缺少 should_display_chat_preview | 2026-11-07 | 发送 0x4e |
| animation 包 entity_id 类型 | 2026-11-07 | writeUByte → writeVarInt |

### 9.2 待验证

| 问题 | 优先级 | 说明 |
|------|--------|------|
| entity_metadata 类型映射 | 中 | 需确认 JavaBinaryStream::readVarInt 读类型索引是否正确 |
| login_plugin_request (0x04, login) | 低 | 离线模式不触发，但正版登录需要 |
| enchant_item windowId 匹配 | 低 | 当前硬编码 windowId=5 |
| player_info update 系列 | 低 | add_player 已实现，update 系列未处理 |

---

## 10. 离线模式注意事项

- Login Success 的 `properties` 为空数组
- Login Success 不写 `strictErrorHandling` (761 才引入, 见 3.1)
- `encryption_begin` 不发送（离线模式不需要加密）
- chat_message / chat_command 的签名字段客户端会发送空值，服务端必须消费但不校验
- UUID 使用 `md5("OfflinePlayer:" . lowercase_username)` 或客户端提供的 UUID

---

*本文件随协议实现同步更新。每次协议变更需在此记录。*
