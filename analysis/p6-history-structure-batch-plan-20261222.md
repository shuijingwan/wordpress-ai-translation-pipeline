# P6 历史中文文章结构修正候选执行检查点（2026-12-22）

**阶段：等待独立的生产批量修正授权。** 本检查点仅冻结已验收的文章正文修正候选。生产工作范围是 `/data/wwwroot/www.shuijingwanwq.com` 对应 WordPress 中经批准的中文 `post_content` 对象，不涉及生产插件源码部署。

## 固定输入

- 原历史计划 `11212c0955bec1e6e0f4ce86c5fbcde1d92d4530d61f0b3cf41ef2c93efe362a`。
- 原计划 ID 序列 SHA-256 `badce7ba83b6fe17ed36b3d3e150ebf11ee180136e8a69dd4997d4b25b4c02ab`。
- 本地固定候选清单 `/home/wangqiang/code/wordpress-ai-translation-pipeline/tmp/p6-history-structure-audit/approved-candidates.jsonl`，SHA-256 `d4fc1fb56ab66f3fa5cf242c617ede3ab1a707af1a02e3c3a1f0d2cef03f55ea`，共 372 篇、964 项精确修改。
- 原始清单和逐篇证据位于 `/home/wangqiang/code/wordpress-ai-translation-pipeline/tmp/p6-history-structure-audit/`。`SHA256SUMS` 的 SHA-256 为 `7fa378348c68fdaec210d3b363c661293c95309e27dcac7482d4c195bd39d2bd`。逐篇 `candidates/<ID>.before.html`、`candidates/<ID>.after.html`、`diffs/<ID>.diff` 与清单共同固定授权范围。
- 只允许清单中通过完整严格验证、实际 Gutenberg editor 校验、实际 WordPress 保存及精确逆补丁验证的 A1/A2 项。85 篇候选仍有 B/C 类待审风险，必须保留这些未授权修改原样。
- 生产共享流水线 SHA-256 `657e882a0100d3aaf0b043417771de32e45e3dce36bcc99106b063220766878b`；生产多语言关系源码 SHA-256 `8c3c4d926ce5885324e7b0c389e35d5f017e9d4b65f78927c72e27b559c58621`。

## 执行前门槛

1. 核验批准的 manifest、全部拟执行正文文件和 diff 的 SHA-256。仅使用 `approved-candidates.jsonl`，保留原 plan 及原顺序。对清单中未获批准的文章、B/C 项及其他审计阶段的中间文件无写入授权。
2. 重读生产原计划、cursor、已发表记录、原生任务、P7 队列、付费回执、P9 通知状态、实际互斥与 WP Cron。重新确认生产源码及 Polylang 同步配置仍符合验收基线。
3. 使用现有外部 `/run/lock/swq-wordpress-cli-cron.lock` 取得安全窗口，在每篇保存时调用 `SWQ_Multilingual_Relations::locked()`，与原生任务的共享互斥机制一致。如当前存在在途工作，待其自然完成，不能强制终止模型请求。没有安全窗口时本批等待。
4. 对每一篇在实际保存前重新验证属于原计划的未完成范围，且为简体中文公开文章，源正文 SHA-256、正式 `history_source_identity`、发布时间、标题、摘要、翻译组及当前有效语种均与清单匹配。查询 P6 当前对象及全部有关联的原生 Jobs、P7 新增内容待办；跳过已完成、已存在目标日语对象、正在执行的任意语种任务、有人工编辑锁、源身份变化或翻译关联变化的对象。对于当前已完成失败的阻断 Job 所指向的 ID 335，仅在完全无在途写入、无部分日语对象及严格身份一致的情况下才进入正文修正。此动作不更新历史运行 option 的 `source_hash` 或重新提交 Job。
5. 在非 Web 目录使用维护任务身份建立带时间戳、权限 0700 的批次备份目录。每篇在生产当时保存原始正文、完整文章字段及发布时间、语言关系及所有关联文章身份、原生任务状态、分类/标签/系列、SEO、媒体关联、原始 SHA-256 和实际修改时间，避免把扫描时的本地快照误当作当前生产备份。验证备份文件 SHA-256 后才继续。使用 WordPress revision API 保存原正文修订，核验实际有可用独立回退内容。
6. 批次执行时避免与维护者编辑同一批文章。原生 WordPress 保存 API 无正文 SHA 比较并交换接口，因此在持锁且没有人工编辑会话的窗口内，紧邻保存前从数据库重新核验当前身份。遇到源文/翻译状态变化立即退出该对象并留待重新扫描。

## 分批保存及校验流程

首批建议选用固定清单中的 ID 335 作为单篇生产写入验收样本。该文章已在实际离线失败回执、原生严格校验、真实代码块渲染、实际 editor 及 WordPress 保存/回退验证。首批结果得以定向核验后，后续按固定计划顺序每批最多 20 篇，完成每批即释放 Cron 文件锁。此批量操作和后续 P6 恢复分别授权。

保存只使用 `wp_update_post(wp_slash(['ID' => $id, 'post_content' => $candidate]), true)`，并严格处理 `WP_Error`。使用原始 SHA 核验的固定补丁结果，所有其他字段提交由原生 WordPress API 保留，不重新序列化整篇文章。正文自然修改时间和修订保留真实记录，原正式发布时间保持一致。

生产 Polylang 配置启用 `post_date`、`post_format` 同步。隔离实测还发现若启用 taxonomy 同步，单纯保存正文也可改变现有英文对象的分类。执行时通过 `SWQ_Multilingual_Relations::run_without_date_sync()` 保持现有翻译日期，且仅在本次源对象的 `wp_update_post` 调用范围内，使用 Polylang 原生 `pll_copy_taxonomies` 和 `pll_copy_post_metas` 过滤器返回空的同步键列表。过滤器仅匹配 `sync` 为真且 `from` 是当前源 ID，使用 `finally` 移除。复用现有正式互斥保护，保持当前全站配置及其他请求行为。该路径在本地启用 P7、日期和格式同步并额外开启分类同步压力条件下通过实际保存及回退。

保存后从数据库核实正文 SHA-256 与固定候选一致，原始 title/excerpt/date/status/slug/author、分类标签系列、媒体、Yoast 元数据、完整翻译组和已存在语言对象正文及元数据一致。校验自然修改时间和原正文 revision，重复运行时若当前已是目标 SHA 且来源与审批凭证匹配则跳过保存。每篇存储独立结果和验证回执。发现原生保存、源身份或关联状态异常时，停止当前批次并按下述精确回退流程处理。

P7 在本轮仍启用 `en` 和 `ja` 新增内容自动化。既有文章保持 `publish → publish`，正文修订不产生新标签或首发事件。372 篇实际保存、回退、重应用期间无新增自动任务、原生 worker 或模型请求，5 个真实历史样本再经正式共享互斥路径验证。生产仍须逐批核对自动任务、模型回执及 P6 记录的变化，禁止因批量保存触发新翻译、改变已有译文或清理已有回执。

## W3TC、Redis、CDN 定向验收

最新只读配置为 W3TC 页面缓存 `file_generic`、Redis Object Cache 启用、数据库缓存关闭。原生配置在文章保存时失效文章页、首页和博客 RSS2，分类/作者/月年归档失效开关关闭。沿用现有 WordPress 清理及多域名缓存兼容机制，不调用全站 `flush_all`、Redis `FLUSHDB` 或全量 CDN 清除。正常 `save_post` 的原生缓存失效必须继续生效。

生产写入获授权后对每批实际变更源文章正式 www URL 建立明确 CDN 失效清单，复用现有腾讯 EdgeOne 精确 URL 客户端及提交/查询回执机制。核实首页、RSS2 及实际显示受影响正文或修改日期的 sitemap 分页，只有确认变化的公开 URL 进入必要的定向清单。若 Origin 仍有旧版本，调用正式 `w3tc_flush_url` 针对实际受影响 URL。正文、链接、代码显示、Canonical、hreflang 及 URL 关系通过比对，并核查英文/日语既有页面及相关缓存。此计划不复用 P6 历史翻译发布 CDN runner 的 offset，也不写其状态，因此不会覆盖 P6 已完成或新生成的失效记录。

## 按文章独立回退

以每篇实际生产保存前备份为准。在同一正式互斥机制下，确认当前正文仍等于本批实际保存候选 SHA、未发生维护者新编辑、没有目标译文或新在途任务、翻译关系及任务身份仍然符合回退边界。校验原始备份 SHA 后，使用同一受保护 WordPress 更新过程恢复原始正文，或者依据可验证的 WordPress 原文 revision 恢复。再次核实原 SHA、原正式发布时间、关联及元数据，并定向更新缓存。若已有新编辑、已有正式译文或任务产生新状态，保持当前现场并由维护者单独核准，避免覆盖正常进展。不以整库或整个 options 快照回滚历史任务、缓存或邮件记录。

每篇成功/跳过/失败/独立回退和缓存回执持久化在生产 Web 根目录之外的本次操作记录中。批次结束重新读取原 plan、cursor、已完成记录、现有 API 回执、P7/P8/P9 保护状态和实际 Cron。保持 P6 原阻断状态直到另行授权其正式 `history-run resume --target=ja`。正式恢复时由当前共享入口重新取得最新源内容身份，按已有完整请求身份规则安全复用付费回执。

## 尚需批准的范围

本检查点的唯一待生产执行对象为批准清单中的中文文章正文，以及这些真实变更所需的对应修订记录、定向缓存失效和独立操作备份。当前阶段全部停留在本地候选验收，未上传或覆盖生产文件，未改写生产正文、配置或历史状态。等待维护者对清单 SHA-256 和具体批次授权。
