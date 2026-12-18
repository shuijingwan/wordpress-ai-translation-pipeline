# GPT-6.2 Sol High 本地适配记录

**当前阶段 — 本地副本修改完成**

核对日期为 2026-12-18。本轮仅在本地仓库内修改和验证，未进行生产访问、文件部署、真实 API 翻译、数据库操作、网络基础设施调整、Git commit 或 push。认证继续由 ANY LLM 的后台配置负责，未读取或记录已配置的 API Key。

## 1. 实际读取的资料与开发基线

- 项目说明和安全边界：`AGENTS.md`、`README.md`、`DEVELOPMENT-BASELINE.md`。
- 历史设计与迁移：`analysis/glm53-migration-local.md`、`analysis/glm52-workflow-call-chain.md`、`analysis/native-workflow-call-chain.md`、`analysis/native-vs-glm52-workflow.md`、`analysis/source-entry-index.md`、`evidence/installed-sources.md`。
- 当前维护入口：根目录 `swq-glm52-translation-tuning.php`，修改前插件版本 2026.11.11.1，Git HEAD `a40f6293a3ed8b48b6352ac420111ebd918f312f`。修改前 SHA-256 为 `426857efa513e872ddfc8b75a03cd6107887126baebba9278ee8c739fd9b9021`，与 GLM-5.3 本地迁移记录的最终摘要一致。
- SlyTranslate 安装态快照 1.9.0。核对了 `sources/slytranslate-installed/slytranslate.php`、`inc/EditorBootstrap.php`、`inc/TranslationRuntime.php`、`inc/ModelProfileRegistry.php`、`inc/ConfigurationService.php`、`inc/Settings.php`、`inc/ClientTranslationWorkflowService.php`、`inc/PostTranslationService.php`、`inc/TranslationValidator.php`、`inc/PolylangAdapter.php`、`inc/MetaTranslationService.php` 以及 `assets/list-table-dialog.js` 的相关入口和实现。
- 阅读 GLM-5.3 迁移测试的请求、响应和整篇流程夹具，核对 Paragraph Run、Plaintext、Token、字段校验和特色图片/媒体测试的加载来源与覆盖范围，并执行下文列出的测试。
- ANY LLM 的生产安装版本不在仓库内。查阅其对应公开连接器 Ultimate AI Connector for Compatible Endpoints 的发行记录以及 GitHub main 分支源码，包括 `inc/class-model.php`、`inc/class-model-directory.php`、`inc/class-provider-factory.php` 和下表文件。

| 连接器公开源码 | Git blob SHA |
| --- | --- |
| [class-provider.php](https://github.com/Ultimate-Multisite/ultimate-ai-connector-compatible-endpoints/blob/main/inc/class-provider.php) | `13d92fec7a82744ee7bad6c06f07e365ba0363ab` |
| [http-filters.php](https://github.com/Ultimate-Multisite/ultimate-ai-connector-compatible-endpoints/blob/main/inc/http-filters.php) | `95e3e2dd494ed8cf4ff9c0393fd53175e7ea848a` |
| [provider-registration.php](https://github.com/Ultimate-Multisite/ultimate-ai-connector-compatible-endpoints/blob/main/inc/provider-registration.php) | `1e57c9552fae2d0b41e1920a4e0732fdf67af369` |
| [class-ordered-provider-transporter.php](https://github.com/Ultimate-Multisite/ultimate-ai-connector-compatible-endpoints/blob/main/inc/class-ordered-provider-transporter.php) | `b9d9ae0b01ffbf03218f36a63dfa3a24e6ebddc1` |

`DEVELOPMENT-BASELINE.md` 所述 sources 路径属于 2026-07-17 的历史排查基线。按照本次指定的本地工程范围和 README 的当前维护入口，直接基于根目录 GLM-5.3 版本开发。历史快照、归档动态 Token 命名空间补丁、原用户未跟踪目录及标签维护脚本均未改动。当前生产安装文件的实时版本和 SHA-256 留待部署前只读核对。

## 2. 当前实现与问题根源

1. `EditorBootstrap::get_available_models()` 将 AI Client 模型元数据中的 `getId()` 作为下拉值，供应商名称作为展示标签。列表单篇和批量调用传递 `model_slug` 给同一个 `translate-content/run` REST 入口。用户所选的 API 模型 ID 为 `gpt-6.2-sol`。
2. 当前 MU 插件在 `rest_dispatch_request` 中截获指定 POST 路由，之前只接受完整匹配的 `glm-5.3`。因此选择 Sol 时会进入 SlyTranslate 原生分块流程，无法复用定制的整篇保护与精确保存。
3. `TranslationRuntime::with_model_slug_override()` 临时设置模型，`translate_text_raw()` 经 `translate_chunk(..., skip_validation=true)` 调用 `wp_ai_client_prompt()`、`using_model_preference($model_slug)`、`generate_text()`。默认模型 profile 使用双语文本框架，SDK 注入输出预算和 temperature，SlyTranslate 可能在 HTTP 参数中注入 `chat_template_kwargs`。
4. 现有 GLM HTTP 参数过滤器及响应过滤器仅识别智谱域名的 Chat Completions 请求和 `glm-5.3`。原有 `pre_http_request` 单请求防护也只计智谱请求，其他供应商端点的 fallback 可能绕过计数。
5. SlyTranslate 有兼容参数失败重试和限流重试路径。其临时 `http_response` priority 1 过滤器还可能将 reasoning-only 内容提升为正文。MU 的 priority 0 响应检查必须在此之前运行。
6. ANY LLM 公开发行记录自 2.0.0 起包含多供应商 fallback。公开源码表明连接器为每个 endpoint 注册独立动态 provider，同时注册聚合 provider。聚合 provider 的 `OrderedProviderTransporter::send()` 按启用供应商顺序构造请求，采用对应 endpoint，遇非成功响应或异常时继续尝试。独立动态 provider 直接调用其 endpoint。Generic 类型使用标准 Chat Completions 参数和路径。模型 slug 是 SlyTranslate 传入 SDK 的偏好，不能单独作为实际发送供应商的证据。连接器公开版本与本站安装版本须在部署前进一步核对。参见 [连接器发行记录](https://wordpress.org/plugins/ultimate-ai-connector-compatible-endpoints/)、[模型传输实现](https://github.com/Ultimate-Multisite/ultimate-ai-connector-compatible-endpoints/blob/main/inc/class-model.php)、[有序 fallback 实现](https://github.com/Ultimate-Multisite/ultimate-ai-connector-compatible-endpoints/blob/main/inc/class-ordered-provider-transporter.php)。

## 3. 最终架构

沿用原 MU Plugin 文件名、类名 `SWQ_GLM52_Translation_Tuning`、四个 WordPress filter 及现有 REST 入口。

```text
POST /ai-translate/v1/ai-translate/translate-content/run
  └─ 精确识别 glm-5.3 或 gpt-6.2-sol
     └─ with_model_slug_override() + run_full_article_job()
        ├─ prepare_single() / source hash
        ├─ 标题、摘要、可翻译 meta 等独立 raw 请求
        ├─ 正文保护 → 单次 translate_text_raw()
        │  ├─ HTTP 供应商调参（GLM 或 OpenAI）
        │  ├─ HTTP 发送前校验模型、端点及次数
        │  └─ HTTP 响应校验 → 现有 Token / Paragraph Run / Plaintext /
        │     翻译质量校验 → 还原 → Gutenberg 结构校验
        └─ 全部字段成功 → apply_single() → 精确正文保存 → 媒体及 alt 同步
```

- `intercept_translate_content()` 仅接受原路由上的两个完整模型 ID。Sol 的大小写/首尾空白归一化为正式 slug；近似名称及其他模型仍走原有入口行为。每个作业在 finally 中恢复模型上下文。
- `tune_openai_request()` 和 `guard_openai_response()` 负责 OpenAI 专属参数及回复校验。由原有 HTTP hooks 调用；GLM 预算、thinking、reasoning_effort、do_sample、timeout 及原有响应校验保留。
- `guard_full_article_request()` 在 raw 翻译期间校验所有非 GET/HEAD 的 HTTP 尝试。正文只允许一次模型生成，试图发送错误模型、错误供应商、其他协议或第二次生成的请求会在 HTTP 传输前失败。GET/HEAD 模型发现属于独立操作，可以继续。OpenAI 请求还校验调参后的最终 body、timeout 和禁止重定向设置，并拒绝通过 pre_http_request 返回的预置成功响应。
- OpenAI 的标题、摘要等 raw 调用各自使用同一发送防护，并在 finally 中恢复字段状态。它们具有单独的请求计数，不与正文混算。所有字段及正文完成以前不会调用 apply。OpenAI 要求 prepare 中恰好包含一个 content unit，多正文 unit 或缺少正文的包提前退出。
- `translate_raw()` 仍调用实际 SlyTranslate raw runtime。OpenAI 会核对 runtime 返回的文本与此前通过 HTTP 响应校验的最终 content（容许首尾空白差异）是否一致。即使上层吞掉异常、尝试 fallback、返回缓存内容或替换回复，未确认来自唯一合法 Sol 响应的字符串都会被拒绝。
- 现有保护、唯一定位 Token 修复、Token 严格复核、Paragraph Run、Plaintext、图片 alt 还原、通用 validator、Gutenberg 签名校验继续执行。Sol 额外要求尾部完整性标记恰好出现一次且位于末尾，并验证除 Paragraph Run 普通 p 重新分段外的原始 HTML 标签及注册短代码。所有这些检查都在 apply 之前发生。
- 保存流程复用 `ClientTranslationWorkflowService::apply_single()`，其 source hash 检查防止过期译文覆盖。Polylang adapter 继续建立文章语言与翻译关系，并处理分类、标签等关系。之后 `persist_exact_post_content()` 使用内容 SHA-256 校验保存结果，`sync_featured_image()` 继续建立/复用媒体翻译关系、同步特色图片和 alt。新建英文译文保持 draft，覆盖旧译文保留目标状态。媒体后处理失败沿用已保存文章加警告的策略。

上述防护覆盖当前定制的整篇文章 REST 作业，包括其独立短字段。SlyTranslate 其他原生能力（例如单独的编辑器内快捷文本或区块翻译）并未改造为此整篇作业。

## 4. GPT-6.2 Sol API 参数及依据

官方文档已实际打开和核对。

- [GPT-6.2 Sol 模型页](https://developers.openai.com/api/docs/models/gpt-6.2-sol) 确认正式 slug、Chat Completions 支持和 128,000 max output tokens。上下文窗口为 1,050,000 tokens，max input 为 922,000 tokens。
- [Using GPT-6.2](https://developers.openai.com/api/docs/guides/latest-model?model=gpt-6.2-astra) 为用户指定 latest-model 导航下的 GPT-6.2 专页，确认 Chat Completions 支持、推理参数以及需移除的四项采样/概率参数 `temperature`、`top_p`、`logprobs`、`top_logprobs`，工具调用使用 Responses。
- [Reasoning guide](https://developers.openai.com/api/docs/guides/reasoning) 确认推理 token 计入输出，high 为可用推理强度，Sol 拒绝 none，首次调试建议预留至少 25,000 tokens 的推理和输出空间。
- [Chat Completions create reference](https://developers.openai.com/api/reference/resources/chat/subresources/completions/methods/create) 为用户提供的旧 reference 路径对应的实际可访问接口文档，核对 `max_completion_tokens`、废弃 `max_tokens`、`stream`、`choices[].finish_reason`、`message.content`、`message.refusal`、返回的 model 和 usage。

实际目标仅为以下 HTTPS 地址的 POST。

```text
https://openai-api.shuijingwanwq.com:8443/v1/chat/completions
```

示例请求（生产中 messages 由现有 SlyTranslate runtime 生成和传递）。

```json
{
  "model": "gpt-6.2-sol",
  "messages": [
    {"role": "user", "content": "Translate this."}
  ],
  "reasoning_effort": "high",
  "max_completion_tokens": 25015,
  "stream": false
}
```

| 事项 | GLM-5.3 | GPT-6.2 Sol |
| --- | --- | --- |
| 模型 ID | glm-5.3 | gpt-6.2-sol |
| 推理参数 | thinking.type=enabled，reasoning_effort=high | reasoning_effort=high |
| 采样 | do_sample=false，保留原逻辑 | 省略不兼容的采样参数 |
| 输出预算字段 | max_tokens | max_completion_tokens |
| 短字段预算 | 原最小 65536，最大 131072 | 独立计算，最低 25000 |
| 正文预算 | 131072 | 独立计算，上限 128000 |
| 流式 | false | false |
| WordPress HTTP timeout | 至少 600 秒 | 至少 600 秒 |
| HTTP 重定向 | 既有行为 | 禁止 |

Sol 预算计算为 `min(128000, 25000 + request_message_text_chars(body))`。25,000 是本地初始推理空间的工程选取，附加每个消息字符一个 token 的保守输出估计，便于长文单请求。该估计包含提示词和受保护正文，无实际 tokenizer 或付费测量，实际推理和译文共享预算。现有 SDK 传入的 GLM 上限与遗留 `max_tokens` 不进入 Sol 请求。HTTP timeout 与重定向属于 WordPress 客户端参数。

Sol 仅构造五项所需 JSON 参数，保留 messages；因此 GLM 的 thinking、do_sample、chat_template_kwargs，以及 SDK 的 temperature、top_p、logprobs、top_logprobs、工具、搜索、流式选项、多个 choices 和格式等多余设置均被移除。严格按实际 endpoint（协议、主机、8443 端口、完整路径）和模型 ID 匹配，其他模型或端点的正常 HTTP 调参和响应处理不受 Sol 适配影响。

响应检查要求成功 HTTP 状态、标准 chat.completion 对象、与请求完全匹配的 model、单个 index=0 的 choice、assistant 角色、finish_reason=stop、非空字符串 content，且无 refusal、tool/function call。拒绝无效元数据、错误对象、异常 JSON、截断、内容过滤和完成用量达到预算的响应。若兼容网关未返回 usage，则依靠 finish_reason、最终内容及后续完整性校验。拒绝 reasoning-only 内容发生在 SlyTranslate 的 reasoning 提升 filter 之前。

## 5. 链接防护

Sol 短字段与正文提示新增精确复制 URL、保留现有联盟参数和禁止引入 utm_source=chatgpt.com 的规则。校验使用有序 URL 签名，保留重复次数、查询参数内容及顺序，并覆盖普通 URL、裸域名带查询路径、带参数的相对路径、HTML 链接/媒体属性、Markdown 目的地址。

正文的 URL 校验在最终 Token 复核后、还原前覆盖所有模型可见内容，包括 Plaintext 与 alt 的逻辑文字。代码块、图片 src 等隐藏字段由原始 Token 或原始标签精确恢复。Code Block Pro 的可翻译 Plaintext 会根据已经校验的逻辑文字重新生成 JSON attributes 及显示 HTML，因此校验逻辑 URL 值能够避免将合法的 JSON/HTML 序列化副本误判为新链接。新增测试同时确认实际还原结果的逻辑 URL 和 HTML 中的参数保持完整。发现不一致时直接返回错误，保留原文中已有的合法 utm 参数（包括原文已有的 utm_source=chatgpt.com）。无删除参数或 URL 清洗逻辑。PolylangAdapter 保存标题和字符串 meta 时调用 WordPress sanitize_text_field()，该函数可能移除 URL 中合法的百分号编码。Sol 作业在 apply 前预校验这些字段的既有清理结果，发现 URL 变化即退出，包含跳过标题翻译的情况。[WordPress 函数文档](https://developer.wordpress.org/reference/functions/sanitize_text_field/)

## 6. 离线验证结果

PHP CLI 8.5.4。全部 12 次相关测试运行成功，合计 752 项 PASS 断言（既有 347，新增 405）。所有下列运行没有 PHP warning、notice、deprecated 或 fatal error。

| 测试运行 | PASS |
| --- | ---: |
| `php swq-plaintext-structure-test.php` | 20 |
| `php swq-token-validation-test.php` | 13 |
| `php swq-adjacent-token-repair-test.php` | 22 |
| `php swq-tail-struct-token-repair-test.php` | 32 |
| `php patch/token-normalization-tests.php` | 5 |
| `php swq-paragraph-run-test.php` | 78 |
| `php swq-field-assistant-validation-test.php` | 16 |
| `php swq-glm53-migration-test.php` | 70 |
| `php swq-glm53-migration-test.php --workflow` | 25 |
| `php patch/featured-image-media-sync-tests.php` | 62 |
| `php patch/featured-image-sync-tests.php` | 4 |
| `php swq-openai-sol-test.php` | 405 |

新增测试通过真实安装态 SlyTranslate 1.9.0 runtime、模型 profile、提示构建、请求注入、priority 1 reasoning-only normalization filter 和 TranslationValidator。仅用离线 AI Client/HTTP fixture 代替网络发送，用轻量 AST fixture 与 prepare/apply checkpoint 模拟数据库相关依赖。约 114,823 字符文章在标题和摘要各自完成后，以唯一的一次正文请求到达 apply checkpoint，校验恢复后的正文、代码、短代码、Gutenberg/Paragraph Run、普通链接、联盟参数、preformatted/Code Block Pro Plaintext、图片 alt、draft 和 source hash。覆盖跳过标题及覆盖已有目标状态，拒绝多个 content unit。

异常测试覆盖错误模型、错误端点/端口及不同协议、收到 fallback 前后的失败、即使吞掉 fallback 错误也拒绝、late HTTP 参数污染、预置成功响应、无 HTTP 响应缓存、响应替换、截断、缺失 finish reason、拒绝、空回复及仅思考、malformed JSON、HTTP 429/503 和超时、错误 object/role/index/usage、多个 choices、尾部标记缺失/错位、重复和损坏 Token、HTML/短代码错误、Paragraph Run 不合法、URL 注入/删除/改写、字段 URL 报错以及标题、meta 保存清理导致百分号编码 URL 变化等。失败包不进入 apply。

GLM 原有测试断言保持原样且全部通过。新增 mixed-model 测试在连续多个 OpenAI 作业后再次通过实际 SlyTranslate runtime 处理 GLM，验证两项独立字段和整篇一次正文、GLM 的 65536/131072 预算、thinking enabled、do_sample=false 及无 OpenAI 预算字段。

媒体回归直接运行现行维护文件对应的 62 项测试，其中也包括原精确保存失败不执行媒体同步、媒体处理失败仅产生警告、Polylang 关系、附件 id/path、alt 同步和 HTML 实体处理。附件路径匹配时忽略查询参数的既有测试只涉及识别图片与附件的关系，正文 URL 校验和保存不受该查找逻辑影响。旧特色图片测试 4 项亦通过。历史 Plaintext、Token 及特色图片旧测试仍按原来的历史文件加载来源运行；根目录当前版本已被新测试及 GLM 迁移测试覆盖。过时的 `patch/run-featured-image-tests.sh` 要求现行文件和历史 sources 文件 SHA 相同，按 README 直接运行两项 PHP 测试。

13 份相关 PHP 文件通过 `php -l`，`git diff --check` 通过。测试日志位于 `/tmp/swq-openai-sol-regression.xfDohd/`。

## 7. 修改文件和待部署文件

| 文件 | 修改内容 |
| --- | --- |
| `swq-glm52-translation-tuning.php` | 版本 2026.12.18.1，Sol 调参、响应和供应商防护、共享整篇流程接入、URL/HTML/尾部校验 |
| `swq-openai-sol-test.php` | 新增离线回归测试 |
| `README.md` | 更新当前维护入口、支持模型和测试命令 |
| `analysis/openai-sol-integration-local.md` | 本次本地适配、源码证据和后续验收方案 |

MU Plugin diff 为 306 行新增、24 行删除。全量本地补丁为 `/tmp/swq-openai-sol-local.patch`，已通过反向 apply 的只读检查。历史 sources 文件保持原样；本轮无第三方插件部署文件。唯一后续生产待部署文件为

```text
/home/wangqiang/code/wordpress-ai-translation-pipeline/swq-glm52-translation-tuning.php
```

本地 SHA-256

```text
3e9e37f84d5ef82e8590f35934b818bfc96c15f7cb74c25ec661eaa6b4deca32
```

历史记录所示的生产目标路径（部署时必须重新核对）

```text
/data/wwwroot/www.shuijingwanwq.com/wp-content/mu-plugins/swq-glm52-translation-tuning.php
```

## 8. 后续部署与实际 API 验证方案

本轮停留在本地工程交付，由维护者审核后另行安排生产验证。

1. 部署前只读核对生产 MU 文件版本、SHA-256、目标权限和属主，核对实际 SlyTranslate、ANY LLM 与 WordPress AI Client 版本、目标模型在独立 provider 中的注册及 endpoint 映射。核对以非认证元数据为限。
2. 将生产基线与本地版本重新生成部署 diff。以 AGENTS.md 规定的等待部署授权阶段报告本地及生产路径、文件 SHA、修改范围、时间戳备份和验证步骤。取得当次明确部署授权后执行。
3. 在生产服务器备份原 MU 文件，使用带时间戳的备份并记录备份 SHA、属主、用户组、权限，仅上传审核批准的 MU 单文件、保留原属性。执行生产 PHP 语法校验、比对本地/生产/备份摘要并核对关键改动。
4. 在另行授权的实际 API 验证中先使用含标题、摘要、少量正文、链接查询参数、代码、图片 alt 的专用测试文章。确认 Sol 的实际生成端点、模型、reasoning_effort、max_completion_tokens、finish_reason 和使用量，观察正文和字段各自请求计数，检查英文草稿、Polylang 中英文关联、媒体关系以及保存前后正文 SHA。仅记录必要非认证元数据。
5. 使用含 Paragraph Run、Plaintext/Code Block Pro、长代码、短代码和原始联盟 URL 的代表性长文章，检查是否确实一次正文请求完整完成，Gutenberg 编辑器无结构异常，原有 URL/参数逐项一致。用 GLM-5.3 在同类测试文章上回归原有工作流。
6. 在隔离环境使用失败/截断/拒绝/错配回复夹具确认无 apply；实际生产请求如果错误应直接退出，由维护者审核日志和状态后决定是否另行发起。部署验证不自动重试、清除缓存或重启其他服务。

## 9. 仍待解决或实际验收的风险

- 实际生产安装版本及 provider ID、SDK 选择优先级、网关返回字段、网络超时链路未作新一轮生产核验。公开连接器的动态 provider 和聚合 fallback 已有代码证据，生产需检查实际安装版本。若相同 slug 被多个 provider 暴露，SlyTranslate 的 slug 偏好可能选到错误 endpoint，MU 会在生成请求实际发送前拦截；需在审核时确认 OpenAI provider 的实际选择。网关对实际底层模型的声明依据其返回的 model 元数据，应用层无法独立证明网关内部真实模型身份。
- OpenAI 校验严格要求标准非流式 response 对象及确切 `model=gpt-6.2-sol`。若兼容网关使用不同的响应别名、缺省必要元数据或实际传输路径与指定 URL 不同，将安全失败，需要依据真实网关契约评估。
- 128,000 是模型输出上限，25,000 的附加空间和字符估计是离线工程选取。极长文章可能耗尽共享输出预算，高推理强度可能超过 600 秒或其他运行层超时，必须通过授权实测评估耗时、输出使用量和费用。
- URL 校验以可见文本和 HTML/Markdown 链接的词法签名进行保守匹配。与句末标点紧邻、非典型 IRI、复杂 Markdown URL 的边界存在歧义，可能拒绝本可保留链接的输出；需要用真实代表文章补充验收。现有保护和 validator 加强了结构/长度/尾部校验，译文的语义完全性与术语质量仍需要人工审核。
- 离线成功路径到达 apply 前的夹具检查点，保存及媒体测试使用既有 WP/Polylang/DB mock。实际 WordPress 写入、Polylang 关系与 Gutenberg 编辑器表现、额外的字段保存 filter、生产缓存及并发状态需后续端到端验证。原有 apply 和精确保存/媒体步骤属于顺序操作，数据库失败后的事务回滚不属于本次改造范围。
