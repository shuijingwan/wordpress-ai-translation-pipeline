# Development baseline policy

SlyTranslate MU Plugin 后续修复必须遵守以下规则：

1. 每次处理新 Bug 前，先从生产环境当前实际文件重新只读取得基线，并记录生产版本和 SHA-256。
2. 新修复只能基于已核验的当前生产基线制作，不得默认使用历史候选文件。
3. 部署前 diff 必须以当前生产文件为基准。
4. 不得自动合并任何标记为“未部署”或“未批准”的补丁。
5. 特别禁止默认合并 `archive/unreleased-token-namespace-2026.07.17.17/` 中的动态 token 命名空间补丁。
6. 若新 Bug 与归档补丁代码重叠，交付报告必须明确列出是否包含归档补丁中的修改。
7. 只有用户在当前任务中明确授权后，才可重新评估或合并归档补丁。

截至本次收尾，默认开发文件 `sources/mu-plugins/swq-glm52-translation-tuning.php` 已恢复为生产基线 `2026.07.17.16`，基线 SHA-256 为 `965f4b90f35a9f1b02979c7d440632fef92ae158bba6b92248602d599a42b2f0`。

2026-12-18 更新：当前正式维护入口为仓库根目录 `swq-ai-translation-pipeline.php`。上述 2026-07-17 开发基线属于历史快照。每次新生产部署仍须先核对实际安装文件，参见 [命名及部署记录](analysis/ai-translation-pipeline-rename-deployment.md)。

2026-12-20 P0：生产 `swq-ai-translation-pipeline.php` 基线 `2026.12.18.2`，SHA-256 `16731135fa7bfebd6baee036857579ef07773b3cbc3fe353abba3e064ee84b88`。生产 SlyTranslate 插件头 `1.11.4`，`PolylangAdapter.php` SHA-256 `00cecb4ca1ed349235cd7192b396cd4a7b8bf7652b918a4ee2b103b8914bc21b`。本地候选基于这些已核实源码，未将历史未部署补丁并入。新增 MU Plugin `swq-multilingual-relations.php` 及主流水线媒体关联候选均待独立部署授权。

2026-12-20 P1：用户正式接受 P0 本地成果，允许在冻结的 P0 checkpoint `b6eeaf5d189d21174bc6f95449dd89ac1265a1d5` 上继续改造。P1 再次只读核验生产流水线 SHA-256 `16731135fa7bfebd6baee036857579ef07773b3cbc3fe353abba3e064ee84b88` 及相关原生插件字节。没有自动合并任何历史未部署归档。P1 两份共享 MU Plugin 版本 `2026.12.20.2`，配套链接清理候选与 P0 两个独立仓库 checkpoint 均待正式部署授权，详见 [P1 工程记录](analysis/multilingual-p1-20261220.md)。

2026-12-20 P2：用户接受 P0/P1 工程交付，以 P1 checkpoint `caf93160198f859ac83c1e5e7469e5bf1b8548b8` 为正式本地开发基线。生产只读复核 2026.12.18.2 流水线及 P1 记录的原生源码 SHA-256 保持一致，未合并历史归档。P2 两份候选 MU Plugin 版本 2026.12.20.3，配套缓存候选 `4864c27126db029182c2be740c301954f9231960`。生产、网关及日语正式配置仍需独立明确授权，参见 [P2 工程报告](analysis/multilingual-p2-20261220.md)。

2026-12-20 P3：用户接受 P2，本地基线为 `e04852dc8375bb16771a062d1075b9c4db1d36c3`。真实 Sol xhigh 隔离验收发现已存在空 Gutenberg 段落与普通段落 run 校验的固定边界冲突，修复主流水线至 2026.12.20.4、prompt policy v15。已有真实响应原样重放，不重复付费。生产 15 个相关文件 SHA-256 及六篇实际中英文文章/关系只读复核一致。P2 共享关系、缓存等依赖候选保持正式基线；P3 正式结果见 [P3 工程记录](analysis/multilingual-p3-20261220.md)。继续等待独立生产部署授权。

2026-12-20 P3 定向收尾：以 `eebe93a0980de0737e25a83327898c4f943e8b7c` 为父 checkpoint。主流水线候选 2026.12.20.5（prompt policy v16），共享关系候选 2026.12.20.4。语义范围、媒体标题和 Yoast 主分类共享修复完成，三篇真实已验收译文仅定向修订术语和媒体标题及主分类映射，全部原始题目、摘要和正文 SHA-256 一致。其他仓库正式依赖不变。无新增真实 API 请求；生产指定 15 文件及六篇中英文样本的内容和关系只读复核一致。详见 [P3 定向收尾工程记录](analysis/multilingual-p3-closeout-20261220.md)。

## 2026-12-26 共享翻译生产基线

以生产文件 SHA-256 区分同一版本号下的修订。正式源码在仓库根目录，安装位置为 WordPress 的 `wp-content/mu-plugins/`。本次收尾核对了以下两个版本。

| 文件 | 版本 | SHA-256 |
| --- | --- | --- |
| `swq-ai-translation-pipeline.php` | 2026.12.22.1 | `472a316c3eed40411fcf46d4bafccf3cce306ad9160d7ff3643f349d4c5ae775` |
| `swq-multilingual-relations.php` | 2026.12.22.1 | `e6460cf05344a31015179b92e3ddbca00e9bc72574cad232e0f432746ce24835` |

生产站点外的备份目录均在 `/data/` 下。时间戳使用 UTC。下表的插件哈希按上表文件顺序列出，分别对应各次部署前的版本。

| 部署 | 备份目录 | 流水线 SHA-256 | 关系插件 SHA-256 |
| --- | --- | --- | --- |
| URL、Plaintext、预检与覆盖 | `swq-mu-20261226T080514Z-Ue4Sfq` | `2ed63258807bc8be4184342bb017e2cdc8ccd61a900cc0615da3cba5e6a8d467` | `48604ceaee74398035614293a2d3bbd78b14225145b9b046bf812bea40ddcf9d` |
| 普通任务调度 | `swq-scheduler-20261226T093620Z-SLh413` | `1b9c3a501eab1b2e15e73c2c8447046926edbed589d4a0cb9dcbf13052d1a537` | `16cb1d701aa414761ade5ed9e87ef1fa1590b3d5169b43bbfe397d1c7624f412` |

插件回滚须独立授权。在原 Cron 互斥锁内核实无在途执行，先核对普通任务的业务键、原生任务及回执。存在新版未结任务时先处理兼容性。按对应部署批次校验备份哈希及 PHP 语法，保留属主、组和权限，成对替换后复核哈希和自然调度。

文章备份已通过 `sha256sum -c SHA256SUMS`。以下目录保存各次变更前的 `backup.ser`。

| 文章 | 备份目录 |
| --- | --- |
| 3869 / 29202 | `swq-plaintext-20261226T082308Z-3869-ce4511ca` |
| 3924 / 29221 | `swq-plaintext-20261226T095540Z-3924-f0dc1965` |
| 3986 / 29235 | `swq-plaintext-20261226T101159Z-3986-7b5dc382` |
| 4723 标题 | `swq-title-20261226T103815Z-4723-91a5b16b` |

恢复前核对现有文章、译文关联和任务状态。按获批范围通过 WordPress 和 Polylang 接口恢复指定字段，核对原始内容、元数据、分类、媒体及关联。历史计划与请求回执仅用于核验。生产验收结果见 [README](README.md#共享翻译流水线与生产验收)。

2026-12-27 共享关系插件 2026.12.27.1 以正式提交 `4186f44` 为基线，移除仅供翻译 CDN 清理的工作记录及自动消费者。主翻译插件、已验证 URL 字节保护和发布回执保持不变。部署和回滚均须保留[自动清理退役策略](analysis/cdn-cache-policy.md)。
