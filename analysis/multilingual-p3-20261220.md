# P3 真实日语翻译工程验收记录

2026-12-20（Asia/Shanghai）。阶段为本地副本修改完成。用户本轮明确授权生产独立网关只读核验、既有 OpenAI API 授权机制下的真实翻译、隔离 WordPress 保存及 5 美元预算。生产部署、生产数据库写入、历史标签合并、日语正式上线仍未授权。

**三篇真实日语译文均已保存为隔离库草稿，176 项逐篇工程校验全部通过。** 实际 API 生成 55 次，全部 HTTP 200、实际响应模型 gpt-6.2-sol、finish_reason=stop、service_tier=default。按返回用量及官方价格估算 USD 0.262347，保守预算记账 USD 0.273103。实际账单尚未取得。日语语言质量交付人工复核。

## 1. 基线及生产实际调用链

| 仓库 | 进入 P3 的已核实 HEAD |
|---|---|
| wordpress-ai-translation-pipeline | `e04852dc8375bb16771a062d1075b9c4db1d36c3` |
| wordpress-polylang-w3tc-cache-compat | `4864c27126db029182c2be740c301954f9231960` |
| tag-merge | `f02ae809a67fbefeb74d348180afb28333f0e3af` |
| wordpress-blog-link-sanitizer | `560ae59d4467ffc751d5ac9354cf11977b5a760b` |
| wordpress-ai-excerpt-backfill | `e2fd42f3c090aafd7adf24d564b924328a39ff0f` |

已复核 [P2 正式记录](multilingual-p2-20261220.md)，继续采用 P0/P1/P2 已冻结实现。通过现有 zgocloud SSH 入口只读定位独立网关 `/usr/local/nginx/conf/vhost/openai-api.shuijingwanwq.com.conf`，仅提取允许的公开指令、授权头是否透传、上游是否为官方 Host 和证书有效期。网关监听 HTTPS 8443，转发至官方 OpenAI HTTPS；证书有效至 2027-03-18；实际启用 SNI 和上游 TLS 校验，动态 DNS resolver 关闭 IPv6，关闭 proxy_buffering 及 proxy_next_upstream。独立网关实际生效 vhost 超时如下。

| 环节 | 实际值 |
|---|---|
| 网关 resolver / connect | 5 秒 / 15 秒 |
| 网关 proxy_send_timeout | 600 秒 |
| 网关 proxy_read_timeout | 660 秒 |
| Connector Sol HTTP | 600 秒 |
| PHP CLI max_execution_time | 0，memory_limit 512M |
| FPM request_terminate_timeout | 600 秒，14 个 max_children |
| 前台 FastCGI / 后台 FastCGI read | 150 秒 / 600 秒 |
| 实际系统 Cron | root 每 5 分钟 PHP CLI 调用 wp-cron.php，未使用 flock |

生产仍为 `DISABLE_WP_CRON=true`，SlyTranslate 无 Action Scheduler、未保存队列 job。P2 外部 Cron-only 兼容模式尚待部署及配置授权。隔离站实际使用 `DISABLE_WP_CRON=false`、`SWQ_EXTERNAL_CRON_ONLY=true`，通过正式 bulk Ability 入队、检查原生单次 WP-Cron event、CLI 调度 P1 worker。worker 使用每个 job/post 的 MySQL GET_LOCK(0) 和短结果写入锁，已存在任务结果防重复；事件取出后进程若中止，不自动重发付费请求。独立系统 Cron 上线前应针对现有 CLI runner 增加互斥。P3 最慢实际生成请求为 73.053337 秒，三篇样本证实现有 600/660 秒单次调用链可行。更多输入或实际 xhigh 输出逼近 600 秒的场景仍需按真实耗时核验。生产同步后台整篇任务可能总耗时超过 600 秒，继续采用 CLI 路径。

凭据通过原有 production Connector provider 配置仅在阿里云主机 PHP CLI 进程内存中使用，经已核实只读事务读取、rollback 并关闭连接，在远端内存中完成 HTTPS 请求。不将认证值复制到本地、打印、存入审计文件或 Git。一次真实有授权的 GET /v1/models 返回 HTTP 200、Sol 可见、TLS 验证成功、耗时 1.245517 秒。隔离 WordPress 采用本地非秘密 Connector placeholder；此后的模型发现由该真实探测结果限定为 Sol。正式流水线生成的最终 Chat Completions 请求体经过自身 HTTP guard 后，由 P3 专用 SSH 转发测试脚本送达同一正式 API endpoint；实际收到真实响应并执行正式 http_response guard、原有验证和原生保存。每次实际送达的原始 JSON SHA-256 与隔离流水线生成的最终请求一致。这一传输方式仅供本轮隔离验收，生产仍将使用原生 WordPress/Connector HTTP 机制。其他网络、邮件、模型、域名和重定向均保持隔离阻断。

## 2. 源数据与隔离环境

2026-12-20 16:45:34 通过已建立的无 WordPress bootstrap 的 mysqli 只读事务，从实际数据库导出三篇中文原创、其既有英文译文、题目、摘要、原始 Gutenberg post_content、语言、分类、标签、系列、必要文章元数据、特色及正文附件。导出严格限制字段，未获取作者个人信息、生产授权信息，未使用前台 HTML 代替正文。所有原始样本、完整标签关系、真实 API 响应、日语译文和数据库备份位于 Git 忽略且权限受限的 `tmp/p3-audit/`，P3 专用脚本位于 `tmp/p3-work/`。

| 中文 ID | 英文 ID | 原文 raw bytes | 中文 raw SHA-256 |
|---|---:|---:|---|
| 9448 | 11097 | 1,440 | `46e55e0e56e8d7dea5f3a47d584b2f01c6009db4be6afb688a5bfe4045d232bb` |
| 16915 | 16940 | 9,365 | `41eaa217f0ca42dc082cf5f1f1e03474a0a5598d5480936d26e7ed0173b2380f` |
| 13834 | 13896 | 23,783 | `3ba2d8fcbf3cc68801656315236e8dc8979ee24a913ba89dfae4278991952f17` |

为满足本轮用户授权的目标语言术语验收，仅隔离库显式启用 slytranslate_translate_terms=1，自动发布持续关闭。生产默认选项未改。

隔离 WordPress 7.2、Polylang 3.9.3、SlyTranslate 1.11.4、Connector 2.2.1、PublishPress Series 3.2.1、Yoast SEO 29.1、TMS 1.1.0、Twenty Twenty-Five 1.5 及 P2 候选。真实前端渲染另启用生产实际 Code Block Pro 1.28.3；Gutenberg 24.6.0 为生产启用版本，本轮用 WP 7.2 自身 Gutenberg 核心解析器和真实 Code Block Pro 履行结构及渲染检查。专用回环 MySQL 8.0 库 `swq_p3_live` 从只读快照重建六篇实际原文和既有译文、20 个相关附件、36 个相关非标签术语、19,733 个历史标签和 35,236 条标签-文章关系（其他相关文章仅为合成 ID/状态/语言占位对象）。六篇实际文章原始正文、标题、摘要、状态、语言及关联导入后逐项等值核验。数据导入使用本地 SQL 精确保留 WordPress 原始内容和序列化关系，而后由真实 WordPress/Polylang API 实施翻译；本地站点使用隔离 Host，公共媒体 URL 保持实际生产资源 URL，服务端没有请求远程媒体。

## 3. 真实请求与预算

用户授权总额 5 美元。每个真实生成前，在独占锁下将最终请求 hash、实际 UTF-8 JSON 字节长度加 4096 的保守输入 token 上界、完整 128,000 completion token 额度以及最高可能费用预留写入并同步本地 budget-ledger.jsonl。Chat Completions 模型省略 service_tier 时使用项目 configured tier（auto），故预留考虑该 API 可使用的 Fast 2 倍费率；12 小时显式缓存选项属于 Responses API，当前实际 Chat Completions 默认 30 分钟缓存写入费率。所有输入上界均低于 272k。单次最高预留 USD 2.691245，整个过程中已结算保守额度加当前预留最大 USD 2.863205，低于 5 美元。每次顺序发送，实际计量返回后释放未使用预留；未知响应、超时或失败未取得用量时会保留最大预留并阻断继续请求。没有发生预算阻断、HTTP 失败、无用量的响应或请求重试。

正式请求为 `gpt-6.2-sol`、`reasoning_effort=xhigh`、`max_completion_tokens=128000`、`stream=false`，600 秒 HTTP 超时，零重定向。所有 55 个实际生成均核实响应 model 和 stop。实际返回 service_tier 全部 default，无降级、跨模型回退或实际生成重发。 reasoning_tokens 是接口报告的完成 token 子集，不能独立验证模型内部过程。

| 样本 ID | 实际请求 | 输入 | 缓存读 | 缓存写 | 输出 | 推理（含于输出） | 总量 | 估计 USD | 保守预算 USD | API 请求时长合计(s) | 整篇 worker(s) |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 9448 | 20 | 10,715 | 0 | 2,885 | 2,663 | 1,644 | 13,378 | 0.049503 | 0.053422 | 71.830 | 106.307 |
| 16915 | 17 | 10,485 | 0 | 3,881 | 7,331 | 4,949 | 17,816 | 0.096221 | 0.099527 | 111.902 | 140.027 |
| 13834 | 18 | 13,232 | 0 | 6,177 | 8,707 | 3,779 | 21,939 | 0.116623 | 0.120154 | 127.845 | 157.348 |
| **合计** | **55** | **34,432** | **0** | **12,943** | **18,701** | **10,372** | **53,133** | **0.262347** | **0.273103** | **311.577** | **403.682** |

13834 初次完整作业在 92.130 秒时被正文校验安全拦截，修复+重放后的 worker 为 65.218 秒，包含两段 worker 的耗时为 157.348 秒，含中间定位与修复的真实总时间约 447 秒。首次标题、摘要、正文 3 个实际生成均正常返回并全部记账；恢复时按完全一致的请求 SHA-256 重放三份真实响应，通过同一严格校验，新增的 15 次生成仅处理此前未请求的必要术语及媒体等。重放不产生实际 API 用量，预算台账以 55 个 paid reserve/result 为准，避免将流水线重放时重复记录的 trace usage 计入 API 成本。

标准估价采用官方每百万非缓存输入 $2、缓存读取 $0.10、默认缓存写入 $2.50、输出（含推理）$10；缓存写价代替相应输入价。总理论费用 0.2623455 美元，逐请求向上微美元取整为 0.262347。保守预算按未缓存输入上界计入，剩余授权保守额度 4.726897 美元。本轮未取得 OpenAI 结算账单或额外计费分类，真实计量由接口返回，费用为按当前官方价格的估算。官方依据：[Sol 模型与计价](https://developers.openai.com/api/docs/models/gpt-6.2-sol)、[Chat Completions service_tier](https://developers.openai.com/api/reference/resources/chat/subresources/completions/methods/create)、[缓存计价](https://developers.openai.com/api/docs/guides/prompt-caching)、[Fast mode](https://developers.openai.com/api/docs/guides/fast-mode)。

## 4. 实际发现与共享根因修复

13834 首次真实模型正文响应完整、所有保护 Token 及 tail guard 存在，但正式流水线返回 `swq_full_article_paragraph_run_empty_paragraph`，未保存译文。生产原始正文恰好在两个图片块之间含一个作者已有的普通空 Gutenberg paragraph。原始请求 `SWQPARARUNSTART000016END` 标识的区域为 `<p></p>`，真实模型响应逐字符保持该区域。P2 的顶层普通段落分类把源文已有空段落误列入可重分段区域，而目标校验统一禁止新增空段落，于是合法固定排版被误拒绝。该共享缺陷存在于所有语言的段落流程。

P3 将作者原有空/纯标点的无属性普通段落识别为独立固定边界，阻止与相邻自然语言段落合并，保存源 HTML 并要求目标逐字符匹配。校验、恢复及最终 Gutenberg signature 同时保护这些边界。普通自然语言段落仍然严格拒绝模型新增空段、纯标点段、结构漂移及 Token 破坏。本次真实样本源文和译文各恰有一个 `<p></p>` Gutenberg 段落。不存在放行新增空段落或省略内容校验的逻辑。

在保持已有请求原始 JSON 不变的验证版上，将 13834 先前真实生成的三个响应逐一按 hash 重放。首次失败的 job、诊断 trace 以及成功恢复的 job 均保存在私有审计目录。P3 正式候选版本更新为 `2026.12.20.4`，随后统一正文 prompt policy v15 明确要求源文已有的固定段落原样保留，其他自然语句区域继续禁止空段和纯标点段。真实付费请求及重放使用 P2 已生成的原始 v14 提示词，v15 已通过模拟请求及完整回归，未为修改提示词额外调用付费 API。

新增定向测试涵盖固定空段、纯标点段、相邻自然段隔离、原样恢复、拒绝更改/删除/新增固定段、禁止向普通段落插入空段，以及提示词明确保留固定边界。没有对特定语言建立独立核心流程。P0/P1/P2 其他业务职责继续由现有源码维护。

## 5. 三篇实际工程验收

| 源中文 | 既有英文 | 本地日语草稿 | 分类 / 标签 / 系列关联 | 工程校验 |
|---|---:|---:|---|---:|
| 9448 | 11097 | 100009 | 9 / 6 / 0 | 60/60 |
| 16915 | 16940 | 100013 | 1 / 7 / 1 | 47/47 |
| 13834 | 13896 | 100016 | 9 / 10 / 1 | 69/69 |

通过独立核查 P0 真实物理翻译组、源及英文 raw 标题/正文/摘要/状态等值、日语目标 draft、P1 段落 run signature、现有独立 client validator（Gutenberg、HTML、代码/短代码、Plaintext、图片 alt、全部 URL 及联盟参数、语言判断）、无内部 Token、全部分类父层级、目标语精确名称标签唯一性、任意非参与文章标签关系及原中英文媒体文本/特色附件保护。三个目标分别拥有实际特色媒体附件 100011、100015、100018；原始公共图片文件 URL 与其媒体组一致，实际提供日语替代文本。正文内原始 Gutenberg 图片引用及 URL 均保留。

日语实际赋值 17 个不同分类、22 个不同标签（23 条文章标签关系）、1 个共享系列，两个系列样本在生产的中文/英文部分编号为 7、19。真实源系列没有系列分组 taxonomy 关联，目标原生 grouping post 已创建，未凭空生成分组类别。草稿尚无发布部分编号。公开渲染复制库按原文顺序发布后日语相对编号 1、2，原有编号 7、19 保持不变。

本轮精确名称匹配的实际标签正常流程没有触发整组合并，Wayland 已有正式术语关联被复用。独立 SQL 比对隔离库全部原有 35,236 条历史标签-文章关系，缺失 0、原对象意外新增 0，新增仅 23 条日文目标文章关系。真实生产历史标签没有合并或修改。

### 日语渲染与 SEO

本机回环 HTTP 使用真实 WordPress/Polylang、Yoast、TT25 及生产同版 Code Block Pro。实际三篇的 native authenticated preview 及 ja Host authenticated preview 均返回 200、HTML lang=ja、OG locale=ja_JP、显示真实日文标题、canonical 指向目标 Host 的 draft URL。Polylang 在没有跨域 SSO 时原生预览链接使用默认域名，按目标文章语言渲染。Yoast 在认证预览的 robots 元数据为 index, follow，这是实际观察结果；匿名日语 draft URL 均 HTTP 404 且不显示译文标题，日语 Sitemap 不包含三个草稿。

为验证完整公开 SEO，在密闭本地复制库 `swq_p3_public_clone` 临时发布三篇已生成译文，保持原验收库 `swq_p3_live` 草稿未动。真实三篇 × 三语言前端 67 项断言全部通过，包括 HTTP 200、目标 Host 自指 Canonical、zh/en/ja reciprocal hreflang、三个 OG Locale、日语真实标题及实际 Code Block Pro HTML、日语 Yoast post Sitemap 仅包含自己的 Host 和三个样本。原验收库最后再次 SELECT 确认三个目标全为 draft，内容 SHA 与保存结果一致。公开复制库不作为部署或发布结果。

## 6. 复核材料、测试与证据

私有审核包 `tmp/p3-audit/P3-Japanese-review-20261220.zip` 中含每篇 review.md（可直接阅读全文）、中文完整 Gutenberg HTML、日本語完整 Gutenberg HTML、review.json（题目、摘要、分类、标签、系列、媒体、所有语言关联、机器检查）、真实草稿/公开复制 SEO 证据、请求脱敏计量和预算摘要，共 21 个文件。ZIP CRC 检查通过。真实原译文、完整脚本和数据未提交 Git。实际三篇日语语言质量应交给人工复核，特别关注技术术语、自然度、完整性和图片替代文本。

实际隔离草稿数据库独立备份 `tmp/p3-audit/isolated-drafts.sql.gz` 约 1.2 MiB，gzip 完整性检查通过，实际恢复至另一个测试数据库并验证公开渲染。后续可从该私有备份继续审阅，无需重复生成。

实际主要命令（只读/本地操作；任何新增付费请求须按当次预算与授权条件执行）：

```sh
# 当前生产只读快照及实际原文，SSH 只读取生产公开字段。
ssh -o BatchMode=yes aliyun '/usr/local/php/bin/php -d display_errors=0 -d log_errors=0' < tools/p2-readonly-inventory.php > tmp/p3-audit/current-tags.json
ssh -o BatchMode=yes aliyun '/usr/local/php/bin/php -d display_errors=0 -d log_errors=0' < tmp/p3-work/export.php > tmp/p3-audit/samples.json
# 授权的只读模型发现探测与本地夹具准备。
python3 tmp/p3-work/probe.py
for mode in install activate languages refresh; do tmp/p0-php tmp/p3-work/prepare.php tmp/p3-site "$mode"; done
tmp/p0-php tmp/p3-work/import.php
# 实际按样本顺序执行，运行器对每个请求持久化预算及 SHA。
tmp/p0-php tmp/p3-work/run.php 9448 authorized-p3-budget-5
tmp/p0-php tmp/p3-work/run.php 16915 authorized-p3-budget-5
tmp/p0-php tmp/p3-work/run.php 13834 authorized-p3-budget-5
# 13834 修复后的原请求 SHA 重放与剩余必要术语/媒体执行。
# 回归仅使用固定结果，所有真实付费工作结束后执行。
tmp/p0-php swq-paragraph-run-test.php
tmp/p0-php tests/multilingual-integration.php tmp/p0-baseline
tmp/p0-php tests/p1-pipeline-integration.php tmp/p0-baseline prepare
tmp/p0-php tests/p1-pipeline-integration.php tmp/p0-baseline
for id in 9448 16915 13834; do tmp/p0-php tmp/p3-work/verify.php "$id"; done
# 本机两个隔离 HTTP server 分别绑定 8773/8774，复制库专用 guard。
python3 tmp/p3-work/preview_http.py
tmp/p0-php tmp/p3-work/publish-clone.php
python3 tmp/p3-work/public_http.py
python3 tmp/p3-work/assemble.py
```

| 实际结果 | 私有证据（tmp/p3-audit） |
|---|---|
| 网关只读配置及授权模型发现成功 | gateway-directives.txt、gateway-forwarding.txt、auth-model-probe.json、wordpress-runtime.txt |
| 六篇源/既有译文及实际关联原样导入 | import.log |
| 55 个真实生成与 3 次原响应重放，逐笔最大费用校验 | budget-ledger.jsonl、wire/、review/usage-summary.json、review/request-metadata.json |
| 13834 首次安全拒绝与原响应恢复 | article-13834-job-pre-fix.json、article-13834-trace-pre-fix.jsonl、article-13834-recovery.log |
| 176 项真实译文机器校验（60/47/69） | verify-9448.log、verify-16915.log、verify-13834.log |
| 草稿匿名保护及公开复制库 67 项实际 HTTP | frontend-preview-final.log、public-clone-http.log、review/*/frontend-evidence.json、review/*/public-frontend-evidence.json |
| P3 定向段落结构 89 项通过 | paragraph-run-regression-final.log |
| P0 102 项、P1 99 项真实隔离模拟回归（147 模拟生成，137 Sol） | p0-regression.log、p1-regression.log |
| 原有 12 个 offline 结构/Token/模型/媒体入口通过 | 各 *-test.php.log、glm53-workflow.log |
| 35,236 条原标签文章关系保持、最终 3 草稿 SHA | local-final-tag-relations.tsv、final-draft-status.tsv、public-clone-series-order.tsv |

## 7. 生产安全与下一阶段

P3 结束后复核生产 15 个相关安装文件 SHA-256 与 P1/P2 原记录全部相同，生产共享关系 MU 文件仍不存在。对六篇实际文章、100 条文章关联、12 条文章元数据、20 附件、24 条附件关系、46 条媒体元数据、36 非标签术语及 72 条术语关系、两个 series grouping post、语言对象进行两次独立 SELECT 快照对比，全部等值。证据为 `samples.json` / `samples-after.json`、`production-final-hashes.txt`。认证用量发生在本轮明确授权 API 请求，生产文件、数据库、服务、缓存、DNS、CDN、广告配置未发生本代理执行的写入操作。

P3 仅主仓库共享流水线及其纸面/测试交付变更；其余四个仓库 HEAD 与 P2 一致。P3 主流水线候选 SHA-256 `946e0ef478cb4d7fab34a014041f7a8b06b71b8529590b01bcb015d8d426411b`，P2 的共同依赖及部署清单继续适用，主流水线以 P3 新候选替换 P2 旧候选。生产真实安装仍为 P1/P2 之前 2026.12.18.2。

后续首先完成审核包内三篇日文的语言质量复核。正式日语上线需单独授权 P0–P3 协调部署、外部 Cron 配置与独立网关运行确认、三语生产回归、DNS/证书/CDN/Nginx、日语公共菜单及内容、正式翻译预算和草稿审核、历史标签异常处理及有批准的批次合并、广告/隐私消息/统计控制台配置。不得因 P3 隔离实际成功自动发布、修改生产或重放真实 API。保留已完成的本地隔离译文及私有审核包，等待下一阶段决策。
