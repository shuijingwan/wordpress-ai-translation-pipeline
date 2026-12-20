# 多语言 P1 通用翻译流水线工程记录

日期：2026-12-20（Asia/Shanghai）。阶段：**本地副本修改完成**。P0 已冻结，P1 在已接受的 P0 基础上实施。没有进行生产部署、生产历史标签合并、生产配置更改、真实付费 API 调用或 Git 推送。

## 1. 冻结的 P0 与仓库职责

| 仓库 | 正式 P0 本地 checkpoint | 职责 |
|---|---|---|
| `wordpress-ai-translation-pipeline` | `b6eeaf5d189d21174bc6f95449dd89ac1265a1d5` | 唯一的正式文章翻译、术语解析、标签名称精确匹配、中文基准全组标签合并、翻译组保存、恢复日志及历史 URL 规则 |
| `tag-merge` | `f02ae809a67fbefeb74d348180afb28333f0e3af` | 历史维护入口退役、配套共享 CLI、合并完成日志的多 Host 跳转规则导出 |
| `wordpress-polylang-w3tc-cache-compat` | `713ce121400eed881e604833265041056e84d2dc` | 共享事件对应的 W3TC 缓存组失效及精准 URL 清理 |

P0 三仓库真实 diff、候选文件哈希、102 项真实关系检查及旧流水线回归经复查后分别提交。冻结范围未包含改造前的未跟踪文件。主仓库的 `analysis/tag-omission-20261020/` 既有未跟踪文件及 `wordpress-polylang-w3tc-cache-compat` 的 `docs/translation-relationship-cross-host-investigation.md` 保留。P0 业务规则详见 [P0 记录](multilingual-p0-20261220.md)。

P1 的附加配套依赖是 `wordpress-blog-link-sanitizer` 本地 checkpoint `560ae59d4467ffc751d5ac9354cf11977b5a760b`。该仓库继续独立处理普通编辑保存的链接清理。主仓库定义已验证译文的保存范围。`wordpress-ai-excerpt-backfill` 仍是历史中文摘要生成及英文补全工作流，`src/wordpress_clients.py` 显式调用原有翻译 REST 路径并选用 GLM-5.2。没有发现此仓库的独立 OpenAI 翻译 API 调用。其历史计划和现有供应商选择未更改。未新建仓库。

## 2. 实际源码基线与共享根因

真实隔离组件为 WordPress 7.2、Polylang 3.9.3、SlyTranslate 1.11.4、Ultimate AI Connector Compatible Endpoints 2.2.1、PublishPress Series 3.2.1 和 W3TC 2.11.1。实际安装源码从生产指定公共文件只读取得。测试 Connector 选项仅含固定模型、端点及本地无效占位凭据。

| 组件及方法 | 核实的问题 | 实施结果 |
|---|---|---|
| 原 MU Plugin `intercept_translate_content()`。SlyTranslate `AbilityRegistrar`、`AI_Translate::register_editor_rest_routes()` | 旧入口仅拦截少数显式模型的单篇 REST。直接 WP Ability、无显式 model_slug、同步与后台批量可进入原生另一套文章翻译 | 使用正式 `wp_register_ability_args` 和 `rest_endpoints` 替换执行回调，保留原权限、输入和响应协议 |
| `TranslationQueue::process_queued_translation()`、`AutoPublishTranslationService::handle_transition_post_status()` | 后台 worker 直接静态调用 `AI_Translate::translate_post()`。自动发布只负责 enqueue。SlyTranslate 1.11.4 没有 worker 执行回调过滤器 | 更换原 worker action。复用原 enqueue、Action Scheduler/WP-Cron 分发、作业数据、获取进度、取消及自动发布服务。计划发布的无会话请求以原文章作者身份 enqueue，并恢复原身份 |
| `ListTableTranslation::handle_single_translate()`、`handle_bulk_translate()` | 旧式非 JS 入口直接调用 `PostTranslationService` | 保留 nonce、编辑权限、跳转和通知协议，执行统一文章/批量服务 |
| `ClientTranslationWorkflowService::prepare_single()`、`apply_single()`、`MetaTranslationService` | 原生 client apply 可接受缺失或未经结构验证的外部译文。短字符串元字段构建会遗漏超过 1000 字节的值，可能将短序列化数组作为字符串处理，清除配置未进入 client apply | 完整包、source hash、固定结构/代码、URL、权限及状态先校验，统一保存。补全配置型长文本字段，复杂数组依原生每 key 和子键规范翻译，保留 SEO clear 配置、验证结构及 URL。仍通过原生 ClientTranslationWorkflowService 与 P0 Polylang adapter 保存。未将任意未配置的源文章 meta 覆盖至已有译文 |
| 主流水线 `build_content_prompt()`、`build_target_language_*_rules()` | 通用正文含英语语序、英文终止要求、英文 Plaintext 例句。新目标语言无法直接拥有相应写作规则 | 公共结构和事实规则与英文、日文、通用目标语规则分离。英文既有标题、摘要、技术叙事规则与例句保留。日文新增下述规则。正文/字段共用 URL 校验。所有模型共用 HTML/短代码验证 |
| P0 `SWQ_Multilingual_Relations::translate()`。PublishPress Series `orgseries_group_id()` | 术语此前直接调用原生 runtime，使用另一套短字段规则。系列分类实际属于私有 `series_grouping` post，而非文章 taxonomy 直接关联 | 术语字段统一委托主流水线。继续使用 P0 正式名称查询、语言及全组关系规则。系列创建或复用时通过实际 PublishPress grouping post 解析并添加目标语言类别，保留其他已配置目标类别。错误语言的既有归属报告冲突，不猜测删除。3.2.1 原生 `orgseries_set_missing_series_order()` 处理发布文章缺少 part 的关系事件，继续复用现有排序行为 |
| `MediaTranslationService::handle_pll_translate_media()`、`maybe_translate_featured_image_alt()`。主流水线特色图流程 | 新 Polylang 附件复制时原生再调用一次 alt 翻译，随后主流水线又可能使用正文图片 alt 或标题覆盖。既有人工 alt 也会被覆盖。旧正文 alt 暴露以 Han 检测为主，英文描述对日文目标可被隐藏 | 替换新附件文本回调，媒体描述业务规则继续保留。正文图片 alt 优先、已译标题其次，缺少两者时独立源附件 alt 使用正式模型一次。现有已设置 alt（含明确空值）与人工特色图保留。复用附件无重复文本请求。非英语目标暴露混合语描述 alt。独立媒体创建仍分别翻译 alt、caption、description。媒体失败附显式警告，已保存文章保留 |
| `wordpress-blog-link-sanitizer::filter_post_data()` | 旧保留条件只看 `rest_dispatch_request`，Abilities/worker 在保存时可清理原正文的历史 URL，触发本可避免的精确保存修复 | 配套小变更新增 scoped 过滤器，与原有兼容行为一起工作，仅在统一保存的已验证正文范围生效，普通保存仍正常清理 |

所有第三方安装源码保持原样。原生 SlyTranslate 公共静态 `translate_post()` 和私有队列 job option 格式在 1.11.4 不提供更细粒度的注入点。本地维护边界为已注册的正式 REST、Abilities、后台和手动入口。第三方代码自行直接调用原生静态方法不经过这些 WordPress 扩展。未来升级须复查这些 hook、队列 option 结构、原生 client 单元、100,000 字节的私有批量 prepare 限额，以及媒体动作触发时序。升级时运行本文件测试，若原生提供正式执行回调则撤除兼容 worker。

## 3. 统一入口、语言、媒体与模型策略

`translate_article()` → `with_translation_model()` → 原生 prepare（补全配置型元数据）→ 字段/保护正文翻译 → 原有尾部、Token、区块、HTML、代码、短代码、URL、Plaintext、段落区域验证 → `apply_validated_package()` → 原生 client apply、P0 adapter、精确正文持久化与特色图片同步。新增译文草稿，覆盖已存在译文保留现有状态。源与目标的编辑权限均检查。术语通过 `translate_auxiliary()` 使用相同字段策略。系列分组经过原生 PublishPress 分组对象。媒体回调复用同一字段服务。外部 client 提交全部单位且提供当前 source hash，并使用已验证保存路径。client 自行生成的正文由提交者的模型负责，服务器所需的术语/结构化 meta/媒体请求使用正式服务器模型策略。

原生队列作业保存于 `slytranslate_queue_job_<id>`。每条已记录结果的重复投递无额外模型调用。短结果更新以数据库 advisory lock 串行，取消入口使用同一结果锁。后台恢复原发起人的身份，完成后恢复此前身份。取消在字段之间及保存前检查。正在执行的保存操作结束后仍保留真实结果。PHP 在单个文章作业的多个模型请求之间不限 CPU 执行时长，每个 HTTP 请求仍有明确客户端超时。原生进度与 native queue status 可继续查询。若 worker 在保存成功后、记录作业结果前异常终止，应先核查已保存目标，再决定重新投递，保留人工识别并恢复的边界。

`build_target_language_field_rules()` 和 `build_target_language_content_rules()` 按 base locale 组织，`en` 保留原有英文写作规范和软字符范围。`ja` / `ja-JP` 使用自然日语技术博客写法。其它已注册语言，例如 `de`，使用通用目标语规则。日文标题关注主要问题、操作或结果，避免汉语直译和过度名词堆叠。摘要围绕上下文、原因、结果使用连贯句子。正文关注技术用词、授受关系、自然助词和稳定叙事语体，保留事实、顺序、确定性和机器标识。分类、标签、系列、SEO、alt 与 caption 使用适当简明术语或说明。普通译文不套用英文字符范围。非英语目标的普通描述性 alt 可以翻译，即使源 alt 恰好是英文。从源码沿用的 Plaintext 机器证据保守保护继续存在，非 CJK 的混合英文日志/短标签仍有保留原值的情况，需要代表性真实日语验收判断具体语境。

P1 的日文检测属于保守的语言直通检查，针对明显未变化且含较长 CJK 自然语言、没有日文假名的普通文本。固定代码、URL、Plaintext 证据被排除。简短的汉字术语及专有名词可以原样保留。机器结构及完整性验证与真实表达、术语一致性、上下文翻译质量是不同验收对象，固定模拟结果不构成日文写作质量验收。

### OpenAI 请求

生产实际 Connector 2.2.1 的 `CompatibleEndpointModel` 使用 Chat Completions，原网关及请求协议保留。单一 `OPENAI_REASONING_EFFORT` 定义为 `xhigh`。与 `gpt-6.2-sol` 精确匹配的正式请求在 HTTP filter 后由 guard 复核模型、端点、完整请求体、推理强度、超时和禁用重定向。SlyTranslate 显式配置了其他模型时仍可选择该模型。没有显式站点默认及请求覆盖时使用 Sol。后台显式批量固定 enqueue 的模型。自动发布原生调度时不指定模型，执行时与手动使用同一站点默认选择。GLM-5.3 仍遵循自身 `high` 和 thinking 参数，其它提供商不注入 Sol 的参数。

真实 API 协议及限制核实依据为 [GPT-6.2 Sol 模型](https://developers.openai.com/api/docs/models/gpt-6.2-sol)、[Chat Completions API 参数](https://developers.openai.com/api/reference/resources/chat/subresources/completions/methods/create)、[Reasoning 指南](https://developers.openai.com/api/docs/guides/reasoning) 和 [部署检查清单](https://developers.openai.com/api/docs/guides/deployment-checklist)。模型上限为 1,050,000 context、922,000 input 及 128,000 output tokens。正式请求真实捕获字段如下（省略 messages 的提示词和模拟正文）：

```json
{
  "model": "gpt-6.2-sol",
  "reasoning_effort": "xhigh",
  "max_completion_tokens": 128000,
  "stream": false
}
```

每个 Sol 的 raw 正文/短字段传输只允许一次生成，阻断错误供应商、错误模型、不同协议、重定向和第二次请求。原生结构化元字段允许原生逐字段/分片及其同一模型重试，所有生成均经共同 HTTP guard。同样不得切换供应商或降低推理强度。连接超时、HTTP 429、输出 `length`、拒绝、缺失最后正文或结构不合格不得进入文章 apply。保护正文失败后不会自动改用 high 或其它模型。独立媒体失败作为可审阅的非事务后处理警告，已验证文章保留。

从 High 的 `min(128000,25000+消息字符数)` 预算改为使用模型官方完整 128,000 共用输出额度，避免极高推理额外挤占短字段/正文的可生成空间。真实请求仍按使用量计费。依据官方说明推理 Token 属于 output token。HTTP 客户端至少 600 秒，保留更长已配置超时。此前 High 正式实测代表短文和长文 API 分别 6.450 秒和 94.629 秒，但 xhigh 的真实用量、时延、网关/PHP-FPM/reverse proxy 各层超时未通过收费请求验收。未来长文实测应核对这些上游限制并按需求独立授权调整，质量策略保持 xhigh。

实际 usage 日志记录 input、cached input、cache write、output、reasoning、total、service tier 和标准美元估计，按官方当前每百万短上下文输入 $2、缓存读取 $0.10、30 分钟缓存写入 $2.50、输出 $10 估计，大于 272K input 的输入/缓存 2 倍、输出 1.5 倍。估计金额不代表网关结算账单。需以实际上游服务 tier、返回的计量、缓存时长及账单核对。记录不包含 API Key、认证头或真实生产文章内容。日志样例为测试合成用量 `120 input / 20 cached / 10 cache writes / 80 output / 50 reasoning / 200 total`，标准估计 `$0.001007`，实际付费额为零。官方 [模型计价](https://developers.openai.com/api/docs/models/gpt-6.2-sol)。

## 4. 真实隔离工程验证

使用已标记的项目 `tmp/p0-baseline` WordPress 源码、`tmp/p0-php` 本地 PHP 8.5.4 wrapper、仅回环绑定的 MySQL 8.0（`127.0.0.1:32768`）、Redis 7.2（`127.0.0.1:32769`）、四个测试域。P1 在 fixture 中启用 WP-Cron 以验证实际原生调度，只允许模拟 HTTP，`WP_HTTP_BLOCK_EXTERNAL` 保持 true。从未连接生产 RDS。测试通过原生 Connector 及 WordPress HTTP API 生成实际 body，由测试在 `pre_http_request` 的正式 guard 后返回固定响应，并显式运行真实 `http_response` hooks（WordPress 对 preempted HTTP 不再自动运行响应 hook）。未发出外部 API 请求或使用真实密钥。

复现使用 [P0 环境步骤](multilingual-p0-20261220.md) 搭建标记 fixture，仅在该 fixture 中设置 `DISABLE_WP_CRON=false`。安装隔离源码中的 Connector 2.2.1，放入主仓库两份候选 MU 文件、P0 W3TC 兼容及 P1 link sanitizer 候选。以下命令均在主仓库执行：

```sh
FIXTURE="$PWD/tmp/p0-baseline"
tmp/p0-php tests/prepare-multilingual-fixture.php "$FIXTURE" install
tmp/p0-php tests/prepare-multilingual-fixture.php "$FIXTURE" activate
tmp/p0-php tests/prepare-multilingual-fixture.php "$FIXTURE" languages
tmp/p0-php tests/prepare-multilingual-fixture.php "$FIXTURE" refresh
tmp/p0-php tests/p1-pipeline-integration.php "$FIXTURE" prepare
tmp/p0-php tests/p1-pipeline-integration.php "$FIXTURE"
tmp/p0-php tests/multilingual-integration.php "$FIXTURE"
```

- **P1 最终 99 项真实集成检查全部通过，共捕获 147 次模拟生成，其中 137 次为 GPT-6.2 Sol，5 次 GLM-5.3 与 5 次其它兼容 provider 全部按各自策略执行。137 次 Sol 请求均为 `gpt-6.2-sol`、`xhigh`、128000 completion tokens，HTTP timeout 至少 600 秒，非流式、无重定向且请求字段无额外采样参数。**真实 REST / Abilities、手动 admin nonce/redirect、同步及后台 bulk、自动发布（计划发布的匿名 cron）、原生 WP-Cron 存储及实际 worker、取消/重复投递、失败后目标无变化、外部 client 单篇/批量 prepare/apply、editor 单字段及 block 均实际执行。后台 native scheduler test seam 验证多任务分派，另验证非 seam 的实际 WP-Cron 事件。
- 中英文关系先建立，再增日语及德语。真实 Polylang API 和 `term_relationships` / `term_taxonomy` 实际物理组逐成员核对。中英文原始对象/状态、日文和英文覆盖、四语言附件组、手动 alt（含空值）及人工特色图、已有术语复用、长/结构化 SEO、系列和系列分组关联通过。中文正文 SHA 对应内容保持原样，复杂 Gutenberg 组、HTML、代码、短代码、URL/联盟参数、含历史 tracking 参数的正文在全部统一保存入口受保护。
- 固定日文长原文直通拒绝，短汉字术语接受。实际捕获英文规则、日文规则、德文通用规则出现在各自正式请求，日语请求无英文专项标题/摘要规则。GLM-5.3、其它模拟可兼容 provider 保留有效适配且未收到 xhigh。预定发布后仍生成草稿。真实媒体失败警告、独立媒体和标题正文为空时的源 alt fallback、目标非英文时英文描述 alt 均有对应检查。
- P0 `tests/multilingual-integration.php` 102 项全部通过，含跨四语言真实物理关系、标签名称判重、中文基准全组合并、迁移文章、非参与标签保护、三域真 URL、重复执行及中断恢复。固定术语调用 13 次，外部 HTTP 被阻止。

原有 13 个流水线回归入口全部通过（包含真实 WP HTML/hook API 和现有 offline fixture）。独立链接清理测试亦通过。命令：

```sh
tmp/p0-php swq-plaintext-structure-test.php
tmp/p0-php swq-token-validation-test.php
tmp/p0-php swq-adjacent-token-repair-test.php
tmp/p0-php swq-tail-struct-token-repair-test.php
tmp/p0-php patch/token-normalization-tests.php
tmp/p0-php swq-paragraph-run-test.php
tmp/p0-php swq-field-assistant-validation-test.php
tmp/p0-php swq-glm53-migration-test.php
tmp/p0-php swq-glm53-migration-test.php --workflow
tmp/p0-php swq-openai-sol-test.php
tmp/p0-php patch/featured-image-media-sync-tests.php
tmp/p0-php patch/featured-image-sync-tests.php
tmp/p0-php swq-blog-link-sanitizer-compatibility-test.php "$FIXTURE" "$PWD/../wordpress-blog-link-sanitizer/swq-blog-link-sanitizer.php"
tmp/p0-php ../wordpress-blog-link-sanitizer/swq-blog-link-sanitizer-test.php "$FIXTURE"
```

缓存独立仓库 6 个 PHP 套件及页面缓存 snapshot shell 测试均通过，实际 W3TC 2.11.1 + Redis 复验 7 组 × 四 Host 均失效。测试需要本地 Redis 及其依赖 igbinary 扩展：

```sh
for f in ../wordpress-polylang-w3tc-cache-compat/tests/*-test.php; do tmp/p0-php "$f"; done
bash ../wordpress-polylang-w3tc-cache-compat/tests/page-cache-snapshot-test.sh
tmp/p0-php -d extension="$PWD/tmp/p0-php-ext/extracted/usr/lib/php/20250925/igbinary.so" -d extension="$PWD/tmp/p0-php-ext/extracted/usr/lib/php/20250925/redis.so" ../wordpress-polylang-w3tc-cache-compat/tests/redis-generation-integration.php "$FIXTURE" 127.0.0.1:32769
```

测试输出仅包含隔离合成数据，保存在忽略目录 `tmp/p1-pipeline-integration.log`、`tmp/p1-wire-requests.json`（不含提示词正文或认证头）、`tmp/p1-p0-regression.log`、`tmp/p1-w3tc-redis.log`、`tmp/p1-*-test.php.log`。仅提交可复现测试及文档。

## 5. 生产只读核验与后续边界

最终 SSH 仅计算明确指定的公开 PHP 安装文件 SHA-256。`tmp/p1-production-hashes.txt` 为实际输出。生产共享 MU Plugin 尚不存在。本仓库正式生产流水线仍为 2026.12.18.2，cache compat 仍为 P0 改造前字节，sanitizer 仍为 2026.12.19.1。当前第三方文件与测试所用源码完全一致。

| 生产文件（根 `/data/wwwroot/www.shuijingwanwq.com/`） | SHA-256 |
|---|---|
| `wp-content/mu-plugins/swq-ai-translation-pipeline.php` | `16731135fa7bfebd6baee036857579ef07773b3cbc3fe353abba3e064ee84b88` |
| `wp-content/mu-plugins/polylang-w3tc-cache-compat.php` | `614a4f9724fd8f5bdde9cf81ca5d0b992c654c1d0532d65432c872e13fcdd7b9` |
| `wp-content/mu-plugins/swq-blog-link-sanitizer.php` | `069b7e83545d2790292abb730fb595df8fb7d71d7d0fd564ffe71152684144d8` |
| `wp-content/plugins/slytranslate/inc/TranslationRuntime.php` | `76bc7a7e2609b86df71d167db355af589864b70e6f22dfcb6c2a8d095e728c45` |
| `wp-content/plugins/slytranslate/inc/TranslationQueue.php` | `6140b8b526dab04ba06e818728cfd8f566ed4a92590f18329d5ea940c2c4cab1` |
| `wp-content/plugins/slytranslate/inc/AutoPublishTranslationService.php` | `d4e22cd5588050d7af47395bcc1332f613be490b0516512e951086c2bf77cb15` |
| `wp-content/plugins/slytranslate/inc/MediaTranslationService.php` | `4a5eb4549b6a456c841e8c2e74cdd1e8157720d607d1e4f71a2293e74b760dc8` |
| `wp-content/plugins/slytranslate/inc/ClientTranslationWorkflowService.php` | `3a86a0b5dbbc2fa968f751719643ed8fb1001ef6a3a86b32f2dedf3071b773c9` |
| `wp-content/plugins/ultimate-ai-connector-compatible-endpoints/inc/class-model.php` | `9d4d91ab3ed4d8332806bc0dda479a3ecc50b35e03d32d9ca0a9d06058b262ab` |

原生 Polylang adapter、TermTranslationService 与 Polylang translated-object 的生产哈希也与 P0 记录一致。生产旧标签同步/维护文件仍在，未执行。生产数据库未读写。未获得生产全部文件、DB 或服务的全量快照，因此核验范围为本轮相关安装文件，不能由此推断本轮期间任何其它正常运营活动。

待确认事项：生产 RDS 的实际 `slytranslate_prompt`、`slytranslate_prompt_addon`、显式站点默认模型及 GUI 配置只在原生代码层确认读取路径，未读取生产 DB option 值。本轮尝试无凭据的只读 SQL 客户端查询但服务器未提供可直接连接的客户端。未读取认证配置，也未启动生产 WordPress 或执行可能写入的 WP-CLI 查询。候选保留原生模板、全站附加提示词与 GlossaryService，并明确公共完整性和目标语规则优先。部署前通过获准的只读方式确认现有自定义 prompt/addon 无英文硬编码冲突。真实日文语义、作者表达及术语质量，实际网关的 Sol xhigh 识别、响应延迟、用量、计费和完整上游 timeout 链，须在另行授权的小样本正式质量验收中确认。原生队列直接 API 被其它未审计的第三方代码调用、直接手工 Polylang 数据编辑、非本组件并发写入仍受 P0 的已记录维护边界约束。

候选取件如下（主目录 `/home/wangqiang/code/wordpress-ai-translation-pipeline/`，生产目标相对其 WordPress 根）：

| 本地文件 | 生产目标 | 候选 SHA-256 |
|---|---|---|
| `swq-ai-translation-pipeline.php` | `wp-content/mu-plugins/swq-ai-translation-pipeline.php` | `787818b31f60965baa737ff45e2a31fe336eb94af98e42083f7bb15959446d01` |
| `swq-multilingual-relations.php` | `wp-content/mu-plugins/swq-multilingual-relations.php` | `dba25eac08fde7f66d67227d42e0fa24be183e7768f2b1a5ff172a5fdf4747c6` |
| `../wordpress-blog-link-sanitizer/swq-blog-link-sanitizer.php` | `wp-content/mu-plugins/swq-blog-link-sanitizer.php` | `3eb875ab99d3c8ab05dec847621173bd5561a1c80bb7b8c573f6bcec346a` |

P0 缓存候选、退役入口及其哈希依照 [P0 部署文件表](multilingual-p0-20261220.md)，其中主仓库两份 MU Plugin 应使用 P1 新版取代冻结的 P0 文件。生产部署需要当前消息明确授权，再核对目标完整路径、SHA-256、生产 diff、备份位置、所有者/权限，逐一备份及批准文件上传。原生插件不改。部署后先做语法、哈希、实际 MU hooks、现有中英文关系只读核验，再按独立授权使用限定草稿和实际 API 小样本验证。历史标签合并仍需单独固定候选预览、RDS 恢复点及关系/文章/重定向备份、分批日志和恢复授权。自动发布及日语站点配置继续由下一阶段独立决策。
