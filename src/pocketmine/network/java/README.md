# Java Edition interop layer — attribution

This directory implements the Java Edition 1.19.2 (protocol 760) interop
layer that lets Java Edition clients join this Genisys (MCPE 0.14) server.

## Origin: BigBrother

The architecture of this layer is adapted from **BigBrother** by
**shoghicp (Shoghi Cervantes)**, the PocketMine plugin that first let
Java Edition clients connect to PocketMine servers. BigBrother is
licensed under the **GNU Lesser General Public License v3 (LGPL-3.0)**.

This implementation is a rewrite for the Genisys 0.14 codebase and the
1.19.2 protocol: session handling, chunk serialization, block/item/entity
mapping and crafting were reimplemented here, with protocol field layouts
cross-checked against BigBrother's behaviour and the minecraft-data
protocol description (see `src/pocketmine/resources/java1.19.2/`, MIT).

In accordance with LGPL-3.0, this notice preserves the attribution to the
original work and states that this code is a modified/adapted version.
The repository as a whole is distributed under GPL-3.0 (see the root
`LICENSE`); LGPL-3.0 code may be redistributed under GPL-3.0 terms.

## Data resources

Protocol/block/item/entity tables in `src/pocketmine/resources/java1.19.2/`
derive from **minecraft-data** (PrismarineJS), MIT licensed; see the
`LICENSE-minecraft-data.txt` file in that directory.
