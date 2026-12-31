# WordPress AI Translation Pipeline

## 发布与缓存

历史文章、新文章和术语翻译完成后，源站继续验证发布结果并精准更新缓存。CDN 依现有规则自然过期。旧的两条自动清理入口已经退役，保留原始回执，不补清积压。详见[缓存策略、人工精确清理与版本回退](analysis/cdn-cache-policy.md)。

## 中文简介

本仓库用于记录和维护 WordPress 中文技术文章的多语言翻译流程，当前生产支持中文、英文及日文，主要涉及：

- SlyTranslate 定制与调用流程；
- 智谱 GLM 与 OpenAI GPT 翻译质量优化；
- Gutenberg 区块和 HTML 结构保护；
- 代码块、短代码、URL、路径和产品名保护；
- Polylang 中英文文章与媒体关系；
- 英文特色图片媒体附件与 alt 同步；
- 自动化测试、技术排查和生产验证记录。

这是从真实 WordPress 站点实践中形成的站点专用实现，不保证能够直接用于所有 WordPress 环境。使用前应在隔离的测试环境中核对依赖、数据模型、插件配置和 WordPress 生命周期行为。

仓库中的域名、服务器目录、文章 ID、附件 ID 和部署记录可能来自真实生产实践。这些信息本身不是认证凭证。仓库不应包含可用的 API Key、密码或私钥，也不应提交自己的 `wp-config.php`、Cookie、Nonce、数据库导出或其他认证数据。

## 当前主要环境

本项目围绕以下组件工作：

- WordPress 与 Gutenberg；
- Polylang；
- SlyTranslate；
- 智谱 GLM、OpenAI GPT；
- PHP；
- 站点专用 MU Plugin。

具体版本、兼容性和运行环境可能随时间变化，应以实际代码、插件头和仓库中的验证记录为准。

## 仓库结构

- `swq-ai-translation-pipeline.php` 负责整篇翻译、模型请求、回执复用、内容校验和精确保存。
- `swq-multilingual-relations.php` 管理 Polylang 关联、标签合并与恢复、系列同步、首次翻译及中文更新后的覆盖调度。
- `swq-internal-links/resolution.php` 为翻译流水线、离线预览和历史修复提供同一套内链判定规则。
- `swq-blog-link-sanitizer-compatibility-test.php`：与独立博客链接清理插件配合的翻译流水线离线兼容性测试。链接清理插件的正式源码及独立测试由 [wordpress-blog-link-sanitizer](https://github.com/shuijingwan/wordpress-blog-link-sanitizer) 维护。
- `polylang-batch-zh-to-en-tags.php`：本地已退役的旧复制入口，保留安全退出提示。生产仍是 2026-12-09 的旧同步脚本，其 9778 个历史映射审计属于历史证据。P0 统一入口见下文。
- `sources/`：分析和复现所需的源码快照；其中可能包含安装态第三方插件源码。
- `patch/`：测试、补丁、候选实现和验证工具。
- `archive/`：历史候选或未发布方案，不代表当前生产版本。
- `evidence/`：真实技术排查、源码收集和部署证据。
- `analysis/`：调用链、根因和方案分析。

这些目录并不都是可直接安装的正式产品。部署或复用前应确认权威文件、版本和适用范围。

GLM-5.3 迁移的来源核对、参数依据及离线验证说明见 [本地迁移记录](analysis/glm53-migration-local.md)。`sources/mu-plugins/swq-glm52-translation-tuning.php` 保留为历史 GLM-5.2 快照，不作为 GLM-5.3 部署文件。

GPT-6.2 Sol High 的本地适配、供应商防护、接口兼容性及验收方案见 [OpenAI 本地适配记录](analysis/openai-sol-integration-local.md)。

正式文件的供应商无关命名调整、生产切换和验收记录见 [MU Plugin 命名及部署记录](analysis/ai-translation-pipeline-rename-deployment.md)。

OpenAI 网关上游 IPv6 不可达导致的 HTTP 502 已由维护者修复；阿里云连续 12 次无鉴权模型列表请求均返回预期 HTTP 401。修复后的短文、代表性长文生产验收均已通过，故障根因、修复、实际请求、结构与语义验证及用量记录见 [GPT-6.2 Sol High 生产验收](analysis/openai-sol-production-acceptance-20261218.md)。

## 多语言 P0 共享基础设施

2026-12-20 本地完成 P0 改造。生产仍运行原有版本，本次未部署、未执行生产历史标签合并或实际付费翻译。使用生产 WordPress 7.2、Polylang 3.9.3、SlyTranslate 1.11.4 的只读源码，在独立 MySQL、Redis 和四语言模拟域名中验证。

`swq-multilingual-relations.php` 是标签精确名称判定、语言映射及翻译组合并规则的唯一正式维护来源。现有整篇翻译组件保留其模型、正文结构保护、质量校验及草稿保存逻辑。历史合并和 URL 导出由 [tag-merge](https://github.com/shuijingwan/tag-merge) 使用共享 WP-CLI 入口与完成日志，[缓存兼容仓库](https://github.com/shuijingwan/wordpress-polylang-w3tc-cache-compat) 负责指定缓存组失效与精准 URL 清理。

完整的根因、实际验证、测试环境搭建、恢复日志、部署边界及待确认事项见 [P0 工程记录](analysis/multilingual-p0-20261220.md)。

## 多语言 P1 翻译流水线

2026-12-20 本地 P0 checkpoint `b6eeaf5d189d21174bc6f95449dd89ac1265a1d5` 冻结后，P1 将正常 REST、WP Abilities、手动操作、原生后台队列及自动发布的 worker 收敛到保护整篇内容的正式流水线。原生 SlyTranslate 队列调度、状态、取消、ClientTranslationWorkflowService 以及 P0 的 Polylang adapter 扩展继续承担各自职责。

OpenAI 正式翻译模型 `gpt-6.2-sol` 使用 Chat Completions 的 `reasoning_effort=xhigh`，统一完整 128,000 completion token 额度及至少 600 秒 HTTP 超时。旧 Sol High 记录属于历史生产验收。常规字段、术语、系列、媒体及配置型 SEO 数据使用同一请求策略。其他显式模型继续走原有供应商适配。英文规则保留；日语加入专项写作规则和保守的原文直通检测，其他目标语言使用通用规则。

P1 配套链接清理插件采用明确的已验证正文保留过滤器，本地依赖提交为 `560ae59d4467ffc751d5ac9354cf11977b5a760b`。P0 的 tag-merge 与缓存兼容 checkpoint 仍为配套版本。完整真实 WordPress、Connector、Polylang、WP-Cron、W3TC 隔离测试及生产只读哈希证据见 [P1 工程记录](analysis/multilingual-p1-20261220.md)。生产未部署，真实付费模型与日语内容质量验收须另行授权。

## 多语言 P2 日语公共能力与上线准备

P2 在已冻结的 P0/P1 基线上完成生产翻译配置、运行限制、历史标签关系的只读审计，以及真实隔离 WordPress、Polylang、TMS、Yoast、W3TC 三语域名公共能力验证。主流水线增加显式外部 Cron-only 模式（配合已建立的独立 CLI runner）；共享关系增加历史系列顺序预览和批准后执行的原生 PublishPress 入口。

历史标签审计使用 `tools/p2-readonly-inventory.php`、`tools/p2-tag-audit.py` 和 `tools/p2-tag-preview.php`；后者在专用隔离库调用已有 P0 核心预览逻辑。原始生产快照不纳入 Git。缓存兼容 P2 checkpoint `4864c27126db029182c2be740c301954f9231960` 修复译文发布/撤回后其他语言页面的精准缓存失效。完整测试、审计数据及上线授权边界见 [P2 工程报告](analysis/multilingual-p2-20261220.md)。生产继续保持只读。

## 多语言 P3 真实日语翻译工程验收

在 P2 checkpoint 上完成三篇真实原文的隔离日语翻译，模型为 `gpt-6.2-sol`、`xhigh`。55 次真实生成全部取得有效计量，标准费用估算 USD 0.262347，未部署生产。13834 的源文原有空段落首次触发严格校验，P3 修复共享固定段落边界并原样重放此前三个真实响应，未重新付费生成。三篇均保留隔离草稿，通过 176 项实际关系/结构校验、67 项公开复制库 SEO/渲染检查。三篇标题、摘要及正文的语言质量现已获用户正式复核通过。原始验收及私有审核材料路径见 [P3 正式工程记录](analysis/multilingual-p3-20261220.md)。

P3 收尾基于 `eebe93a0980de0737e25a83327898c4f943e8b7c`，通用提示词强化概念范围，统一新建附件标题、兼容相同文本译文复用及人工设置保护，目标分类关联保存后通过 Yoast API 映射主分类。三篇真实隔离日语草稿完成指定修订且全部原文章字段哈希保持一致，未产生新增付费 API 请求。真实四语回归需启用 Yoast SEO 29.1，详细测试及新审核包见 [P3 定向收尾工程记录](analysis/multilingual-p3-closeout-20261220.md)。

## 共享翻译流水线与生产验收

### 新文章表格漏行恢复

2026-12-29 已部署。只读核对确认生产环境的两份 MU 插件均为 `2026.12.29.1`，文件 SHA-256 与本次提交一致。

仅在核对原生任务、当前源文、目标译文和请求回执并获授权后执行原有的 `wp swq multilingual auto resume`。同一版本的新文章若因 `swq_openai_markup_drift` 失败，首先按原请求逐项复用确认成功的回执。缺少回执、请求身份不匹配或响应未确认时停止。首次翻译、历史任务和覆盖任务沿用原路径。

若旧正文重放通过保护标记和 URL 检查，且与原文的标记差异仅为表格中少了一个完整的普通数据行，则在正文提示中加入表格序号和原始总行数（含表头）。正文会产生新的请求身份，可能新增一次全文用量。原回执保留，后续相同请求仍按原有规则核对或复用。新响应必须通过完整校验。仅凭标签无法判断具体漏掉了哪一行，发布验收时应核对原先缺失的内容。详情见[隔离队列回归](tests/automatic-table-recovery.php)。

### 自动通知与 URL 识别

**2026.12.31.5 · 英文句末的 www**。共享 URL 扫描器曾把子域名标签 `www` 后的句点误判为网址的一部分，导致 `swq_openai_url_drift`（`response_boundary`）。现在仅在普通英文上下文中，且后面可识别出新句、块级结束或全文结束时，才把独立的 `www.` 视为正文。内联标签和保护标记切分出的片段末尾不能单独证明句子结束。完整网址、技术操作数和不确定边界仍按原规则校验。

[离线回归](tests/translation-preflight-regression.php) 覆盖 URL 还原前后、Gutenberg 结构和跨片段域名。请求构造、成功回执键和审核恢复条件保持不变。真实响应由维护者在本机原样离线复验，任务恢复需另行授权。

2026-12-28 的[自动失败通知及 URL 识别](analysis/automatic-notices-url-integrity-20261228.md) 已在 `77542ec` 提交，当前生产版本包含这项修复。链接中的候选状态和哈希记录了当时的开发基线。各类自动任务按目标语言记录新的最终失败，复用历史通知的持久化、事件锁和有限重试。已完成的旧任务不补发。F01 已接受 SMTP 最终确认丢失时极少数重复邮件的风险。F02 在完整标签外单独校验相对链接、转义标签及搜索示例，保留 Plaintext 正常翻译。F03 支持属性名与等号之间的一次换行，以及紧贴中日文的示例。属性值仍限于本行和当前结构区域。已识别但值边界不明时安全阻断，核实诊断及回执后再按正式流程恢复。

2026-12-26 的生产基线见 [开发基线](DEVELOPMENT-BASELINE.md)。本轮在 [P6 URL 完整性](analysis/p6-url-root-repair-20261222.md) 和 [P7 调度](analysis/multilingual-p7-scheduler-20261221.md) 的基础上完善了以下流程。

- **源文预检**。标题、摘要、正文、图片替代文本、图注及参与翻译的元数据在模型请求前统一检查。一次汇总可定位的边界问题。URL 提取、保护及译后校验共用原始字节和顺序记录。结合标点、引号和代码上下文识别协议前缀、模块路径、模板与真实地址，保留边界明确的国际化地址。无法确定边界时保留诊断并阻断。
- **Plaintext**。保留自然语言翻译。按上下文识别终端输出、浏览器日志及测试输入，保护整段记录或混合段落中的固定行和代码围栏。还原时校验标记、行边界及内容完整性。
- **覆盖翻译**。通过 `ai-translate/translate-content-bulk` 提交单篇 `post_ids`、源语言、目标语言、模型、`background=true` 和 `overwrite=true`。用 `tasks[源文ID].task_key` 跟踪业务任务。已有目标必须匹配 Polylang 关联。回执绑定目标 ID、源文、翻译单元、结构化元数据和提示策略。保存后核对目标身份与内容。
- **调度**。五分钟协调周期保留已派发任务的执行权，随后优先处理新文章。普通任务按持久化顺序执行，历史计划在每篇交接时确定下一篇的排队边界。覆盖任务单独记账。正常占用时 `pending` 可以没有 `job_id`，应等待自然派发。原生任务丢失、身份不符或翻译失败仍按正式机制阻断并通知。

三篇中文文章共七个 Code Block Pro 区块由 Bash 恢复为 Plaintext，原始代码字节一致。对应日语文章已正式覆盖，保留原 ID、地址、发布时间及关联。

| 中文 | 恢复区块 | 日语 | 调度验证 |
| --- | --- | --- | --- |
| 3869 | 2 个 | 29202 | 覆盖完成，直接派发导致的历史队列冲突促成本轮调度修复 |
| 3924 | 第 2、4、5、7 个 | 29221 | 共享入口登记、等待、派发、完成，历史文章 4717 随后发布 |
| 3986 | 第 2 个 | 29235 | 共享入口登记、等待、派发、完成，历史计划停在 4723 的标题预检 |

后两篇各派发一次，六份新请求回执均成功。两篇正文经离线重放与生产保存结果逐字节一致。中日四个页面的规范网址、缓存读取和 IndexNow 指纹通过核对，IndexNow 返回 HTTP 200。覆盖任务未增加历史完成数。

**历史调度收口**。4723 的标题使用文字端口占位符，触发 `invalid_authority`。将模板改写为“HTTP 地址（服务代号.命名空间:端口）”后，标题、摘要和完整正文通过正式预检。2026-12-26 仅执行一次 `wp swq multilingual history-run resume --target=ja`，原计划从 434/1575 继续。自然 Cron 于北京时间 18:41:40 发布 [4723 的日语译文 29452](https://ja.shuijingwanwq.com/2021/02/08/29452/)，18:46:25 发布 [4734 的日语译文 29454](https://ja.shuijingwanwq.com/2021/02/19/29454/)。两篇均通过正式发布验收，正文哈希、日期和关联与记录一致。计划范围及原 434 条完成记录保持完整，下一篇 4742 自然入队。

### 标题和字符串元数据中的 URL 编码

流水线 `2026.12.27.1` 在历史翻译、新文章自动翻译、覆盖和客户端应用时复用同一套保存检查。WordPress 的 `sanitize_text_field()` 会删除形如 `%2F` 的字节编码。SlyTranslate 的 Polylang 适配器在保存标题和字符串元数据时调用它，注册的元数据清洗器还可能再次过滤。

流水线先校验原文与译文的 URL 值、顺序及边界。仅在已确认的可见 URL 片段中临时保护合法编码的百分号，保持十六进制大小写、参数、片段和相邻诊断文字。正常文本清洗和注册的元数据过滤器照常执行。临时标记只用于本次保存，不进入提示词或请求回执。保存后回读受保护字段，与预先清洗并校验的值逐字节比较。若写入结果有差异，任务返回 `swq_text_persistence_failed`，应检查已有目标后再决定如何处理。

[编码与保存集成测试](tests/translation-percent-url-integration.php) 使用标记为本地测试的独立 WordPress、Polylang、SlyTranslate、Yoast 和模拟 HTTP 传输，直接核对数据库中的标题和 SEO 元数据。使用 P1 准备好的全新隔离库，运行 `php tests/translation-percent-url-integration.php /path/to/local-fixture`。在另一份新隔离库运行 [调度测试](tests/translation-scheduler-integration.php) 可验证原生历史队列和新文章自动发布。第三方适配器或元数据注册方式变化时，升级前需重跑这两项。

## 已发布中文文章更新后自动覆盖

自动覆盖沿用现有的自动翻译配置、目标语言、普通后台覆盖及失败通知。`wp_after_insert_post` 分开处理首次发布和已发布文章更新。对中文普通文章，前后均公开、无密码且有编辑和发布权限时，逐字节比较 `post_title`、`post_excerpt`、`post_content`。任一项变化就为可编辑、已公开、无密码且关联可靠的已有译文登记整篇覆盖。后台请求使用现有正式模型和提示策略。正文比较包括链接属性、代码和区块注释。相同内容、纯元数据变化、自动保存、修订、生成内容、历史维修和恢复均不登记覆盖。额外下架规则仍用于源文资格。

- 编辑请求只登记普通任务。缺译不创建文章，原首次翻译和历史计划继续负责。已完成的历史成员可再覆盖。未派发的自动任务可以合并至最新源文，保持 FIFO 顺序。已派发、恢复中及手动任务保留原身份。新版本独立排队，旧版由原 worker 明确结算。
- 在派发、模型请求和保存前核对源文与目标。已批准的成员必须仍在原组，可新增其他语言。术语解析后、应用层保存前，短事务按 ID 顺序锁定两篇文章，再次核验并在提交前读回。依赖同一可写 MySQL 连接和 InnoDB。不要在外层事务中调用。空摘要显式同步为空，空标题或正文停止并保留译文，修正中文后再处理。
- 用 `wp swq multilingual auto status --source=ID` 按源文核实 `automatic_update`、目标语言、状态、任务键和原生任务。保存后若报告登记异常，先核实已持久化的任务及调度，缺项按普通手动覆盖入口补交。同文再次保存不会补交。`pending` 尚未派发时允许没有 `job_id`。
- 核实目标、关联、内容和请求回执，获授权后才能用 `wp swq multilingual auto resume --task=KEY --target=LANG` 恢复同一身份。原文已变时检查最新任务，旧版不得强制重放。目标有人工修改时先核实取舍。未确认的请求不得自动重发。日语等历史任务在派发后遇到源文变化会停止，核对原生失败后通过既有 `history-run` 的 `resume` 恢复原计划。回滚不能撤回已执行的外部插件回调。
- 历史与首次发布沿用原身份和回执键，在请求、保存及发布前复查中文源文资格。密码或下架限制可单独阻止任务。译文设有密码时禁止自动发布。已经派发的首次任务由核实归属的原生 worker 结算过期项，失败后按语言核对 `auto status` 并显式 `auto resume`。没有目标译文时仍由首次任务负责。旧版遗留的未结算任务需先恢复原 worker，待确认过期结算后再恢复最新版本。
- 中文回到曾经的版本也是一次真实更新。后续请求已取代的旧失败记录保留供审核，不阻止新登记。仍需核对最近一次同版本失败和未确认付费请求。编辑成功后如果覆盖登记失败，请查错误日志及 REST 编辑响应头 `X-SWQ-Translation-Error`。已记录但未调度的自动覆盖任务进入失败通知和 `auto resume` 流程，恢复前先修复调度。
- 在准备好的全新 P1 隔离库运行 `php tests/automatic-overwrite-integration.php /path/to/local-fixture`。测试会实际修改夹具文章、任务及翻译关系，使用 P1 的模拟传输。

## 站内文章链接与历史修复

[共享判定](swq-internal-links/resolution.php) 按[原译引用的位置和语言组](analysis/internal-link-preview-20261229.md)判定。普通引用在原译位置、双向语言组、公开状态及完整永久链接均可靠时跟随当前语言。描述性文字和正常重复引用可转换。中文站单独限制访问时，已公开的目标译文仍可用于普通引用。空链接保留原状。

每个已本地化地址只抵扣一处普通引用。参数或片段必须按完整地址匹配。重复引用按区块和容器位置配对。保留作者标记 `keep-original-link`、明确指定的语言、并列版本、可见网址、技术示例、代码、媒体和结构化链接。缺译和地址冲突保留原址，缺链只记录。目标发布后用新快照重新预览。

### 整篇翻译接入

运行版本 `2026.12.29.4` 已部署并核对三个文件的内容摘要。取件时先放置 `mu-plugins/swq-internal-links/resolution.php`，再更新同级入口 `mu-plugins/swq-ai-translation-pipeline.php`。最后配套更新 `mu-plugins/swq-multilingual-relations.php`。三个文件应作为同一版本取件，避免任务执行中混用版本。子目录文件按需加载，无独立钩子。沿用 SlyTranslate、Polylang、Yoast 和 WordPress HTML / 区块 API。生产运行无需 `tools/`、快照或维修计划。准备含本站日期路径和 href 的中文文章时，缺少共享文件或解析 API 会在发起模型请求前报错。站点结构不支持、Yoast 不可用或单条目标无法核实时保留原址。

服务端与客户端在 `apply_validated_package()` 汇合。只处理中文 `post`。先执行既有模型、URL、标记和结构校验，再重新核实源正文和引用组，逐处替换允许的 href 并反向验证全部字节。将同一结果交给 SlyTranslate 的 content 单元和后续 ACF 合并、清理插件保护、精确保存及读回。原始响应和请求回执保持不变，发布回执使用实际保存的字段。解析仅在本篇范围内按引用去重，原因计数记录为 `internal_links`。内链本地化不单独监听保存事件或创建任务。

首次创建的译文可以还没有 ID、索引或正式地址。已有目标继续受覆盖权限、语言和关联检查约束。被引用的中文文章和目标译文必须在 WordPress 中已发布且无密码，并通过组、日期、正式地址和索引校验。中文站独立的 404 限制沿用上文规则。

### 离线预览

[只读导出器](tools/internal-link-readonly-export.php) 沿用 P6 的独立 CLI 标准输入方式。经授权后才可用已有 SSH 连接传入 PHP CLI，在本机以 `umask 077` 保存到私有目录。使用一致性只读事务，不引导 WordPress。清单含公开无密码正文、语言及翻译组、站点链接设置与 Yoast 永久链接索引。非公开关联成员只留身份元数据。不要提交清单、备份、原始报告或私人操作脚本。

使用本机 WordPress 6.9+ 源码和带 iconv 的 PHP CLI，每次指定新目录。默认扫描全部译文。单篇示例中的 `POST_ID` 需设为要核对的文章 ID。`--post` 可指定原文或译文 ID。

```bash
php tools/internal-link-preview.php "$WP" "$SNAPSHOT" tmp/link-all
php tools/internal-link-preview.php "$WP" "$SNAPSHOT" tmp/link-en --lang=en --post="${POST_ID:?}"
php tests/internal-link-resolution.php "$WP" "$SNAPSHOT" tmp/link-all
```

`summary.md` 和 `stats.json` 给出统计。`articles.jsonl` 含零链接文章。`all.jsonl` 的互斥分组为 `candidates`、`protected`、`unavailable`、`unverified`、`review`、`missing`。缺链单列。位置按区块、容器、序号和 UTF-8 字节标注。报告包含正文片段，仅供私下核对。`plan.json` 包含候选文章和源文摘要、组成员、链接位置、完整新旧地址和预期结果摘要。仅支持独立语言域名和年月日加文章 ID 的结构，严格核对日期、域名及索引。

### 仅限隔离库的保存与恢复

[历史修复入口](tools/internal-link-repair.php) 仅通过 WP-CLI 显式加载。没有接入翻译、发布或定时任务。使用带 `.swq-p0-test-fixture` 标记的本地副本及私有计划目录，两者位于仓库 tmp 或 /tmp。使用独立禁网 MySQL 库 `swq_links`、Unix 套接字、InnoDB、local 环境、关闭 Cron 派发和外部对象缓存。测试引导需先拦截所有 HTTP、模型请求和邮件，设置 `WP_HTTP_BLOCK_EXTERNAL`，进程同时禁用外网。需有正式关系插件、Polylang、Yoast 和有管理、编辑及 unfiltered_html 权限的隔离测试用户。

审核具体变更后，传入独立确认的 `APPROVED_SHA256`。下例只演示单篇。修复筛选按实际写入的文章 ID 和语言取交集，省略筛选即处理清单全量。

```bash
wp --path="$FIXTURE" --user="$ACTOR" --require="$PWD/tools/internal-link-repair.php" swq link-repair apply "$PLAN" "$APPROVED_SHA256" --post="${POST_ID:?}" --lang=en
wp --path="$FIXTURE" --user="$ACTOR" --require="$PWD/tools/internal-link-repair.php" swq link-repair restore "$PLAN" "$APPROVED_SHA256" --post="${POST_ID:?}"
```

首次保存前在关系锁及单篇数据库事务内读取当前正文，重新生成计划并核对所有字段。备份保存于清单同级私有目录 `backup-清单摘要/文章ID`。首次异常停止该批次，已完成文章保留结果。重跑已完成项或恢复时，核对批准清单、实际结果摘要、备份、当前身份和原有关系。允许新增语言，引用目标后来撤回也可恢复。必要映射冲突、正文变化或备份损坏会阻止写入。恢复会更新修改时间，可能触发缓存及索引事件。是否产生修订取决于站点配置。事务无法撤销外部副作用。

[异常与恢复测试](tests/internal-link-repair.php) 在同一类空闲夹具中用 `wp --path="$FIXTURE" --user="$ACTOR" eval-file tests/internal-link-repair.php "$EMPTY_PRIVATE_DIR"` 运行，会创建合成文章。历史清理的合并数据及其准备函数仅保存在私有测试目录，常规命令不含署名清理逻辑。

[客户端整篇保存测试](tests/internal-link-pipeline.php) 使用相同隔离限制及四语言夹具（zh/en/ja/de），需预装上述三个配套文件、独立 HTTPS 域名、日期加 ID 的链接结构、可用的默认分类映射和 Yoast，关闭自动任务配置。运行 `wp --path="$FIXTURE" --user="$ACTOR" eval-file tests/internal-link-pipeline.php`。测试会创建合成文章和页面，在没有 ACF 时用单个模拟文本字段验证 SlyTranslate 合并。

## 博客链接清理插件兼容性

博客链接清理 MU Plugin 的正式源码、独立测试、安装说明和生产部署记录已迁至公开的 [wordpress-blog-link-sanitizer](https://github.com/shuijingwan/wordpress-blog-link-sanitizer) 仓库。独立仓库初始提交为 [2a1cdfd4bb202f014f5c8b7045544c519a7bc9e3](https://github.com/shuijingwan/wordpress-blog-link-sanitizer/commit/2a1cdfd4bb202f014f5c8b7045544c519a7bc9e3)。源自本仓库的原始提交为 [b578ca7c409ace38b4a2307eb93efe10856aa5fd](https://github.com/shuijingwan/wordpress-ai-translation-pipeline/commit/b578ca7c409ace38b4a2307eb93efe10856aa5fd)。正式插件版本仍为 `2026.12.19.1`，原提交、独立仓库远端及只读核验的生产文件 SHA-256 均为 `069b7e83545d2790292abb730fb595df8fb7d71d7d0fd564ffe71152684144d8`。本次仓库归属调整未执行生产部署。

历史生产版本通过 `doing_filter( 'rest_dispatch_request' )` 保留自定义调度覆盖流程的精确正文保存语义。P1 候选还通过 `swq_blog_link_sanitizer_preserve_translation` 过滤器在各正式入口精确保存已验证正文。正常编辑保存继续由独立插件处理。正常保存后的源文包含已清理的链接，翻译继承这些链接。历史源文未经正常保存即发起翻译时，其链接由原有保护和 `persist_exact_post_content()` 按验证结果逐字保存。译文日后经正常编辑保存时也会清理。现有 URL 校验、Gutenberg 签名、SHA-256 验证、模型请求、Polylang 关联和自动翻译循环防护由本仓库正式翻译插件沿用现有逻辑。两个插件各自独立运行。

使用本地 WordPress 6.9+ 源码及对应 `wp-content/plugins/slytranslate/inc/` 适配器源码，并显式指定独立仓库中的本地插件文件路径，运行兼容性测试：

```bash
php swq-blog-link-sanitizer-compatibility-test.php /path/to/local-wordpress-source /home/wangqiang/code/wordpress-blog-link-sanitizer/swq-blog-link-sanitizer.php
```

独立仓库保留 90 项链接清理及保存入口检查。本仓库保留 27 项翻译兼容性检查，直接加载 WordPress HTML API、区块解析器、hook API 及 SlyTranslate 生产适配器，通过内存数据库和 Polylang API fixture 验证保存行为，并调用正式翻译流水线的 URL 校验、区块签名和精确保存方法。两个套件的 117 项通过输出与拆分前逐字一致。测试仅加载指定的本地源码，无站点启动、数据库连接或模型服务请求。此前生产非公开草稿验收记录见独立仓库 README 及上述原始提交。

## 测试

共享流水线的定向回归见 [预检与保护](tests/translation-preflight-regression.php)、[覆盖翻译](tests/translation-overwrite-integration.php) 和 [调度](tests/translation-scheduler-integration.php)。预检套件复用 P9 的离线解析器及原生校验器。调度套件包含覆盖翻译和 P1 集成用例，使用隔离 WordPress、Polylang、SlyTranslate 与模拟 HTTP 响应。

特色图片媒体附件与 alt 同步相关测试可通过以下命令运行：

```bash
php patch/featured-image-media-sync-tests.php
php patch/featured-image-sync-tests.php
```

`bash patch/run-featured-image-tests.sh` 可检查当前正式文件语法并运行当前特色图片媒体同步测试，同时单独校验历史源码快照语法。

Plaintext 区块完整性、受保护 Token 和相邻 Token 修复测试可通过以下命令运行：

```bash
php swq-plaintext-structure-test.php
php swq-token-validation-test.php
php swq-adjacent-token-repair-test.php
php swq-tail-struct-token-repair-test.php
php patch/token-normalization-tests.php
php swq-paragraph-run-test.php
php swq-field-assistant-validation-test.php
php swq-glm53-migration-test.php
php swq-glm53-migration-test.php --workflow
php swq-openai-sol-test.php
```

测试使用轻量 mock/stub 验证站点专用逻辑，不能替代与目标 WordPress、Polylang 和 SlyTranslate 版本一致的集成测试。
Plaintext 历史测试仍覆盖 `sources/` 快照；GLM-5.3 迁移测试另行覆盖当前维护版本的 Plaintext 请求与还原行为。

## 安全说明

- 不要提交真实 API Key、Access Token、Cookie、Nonce、session、数据库密码、私钥或 `wp-config.php`。
- 真实域名、目录和文章或附件 ID 本身不属于认证凭证；安全不能依赖隐藏公开路径或资源 ID。
- 生产操作前必须自行创建可验证备份，并执行语法、依赖和行为检查。
- 从本仓库复制命令时，应重新确认目标路径、权限和环境，避免将示例直接用于其他站点。

## 许可证

仓库所有者原创且有权授权的代码和文档采用 MIT License，完整条款见 [LICENSE](LICENSE)。

第三方代码、vendor 依赖、翻译和资源继续遵循其各自的原始许可证，并不因收录在本仓库而被重新授权。详情见 [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md)。

## English Summary

This repository documents a production-derived WordPress AI translation workflow. It includes site-specific MU plugin code, tests, patches, source snapshots, and technical investigation records.

Original project code and documentation that the repository owner is entitled to license are provided under the MIT License. Third-party components remain under their respective licenses. Users must review dependencies and test the code in a safe environment before production use. No credentials should be committed to this repository.
