# GPT-6.2 Sol High 生产短文与长文验收

日期 2026-12-18（Asia/Shanghai）。

**结论：GPT-6.2 Sol High 短文与代表性长文生产验收全部通过，可用于正式博客英文草稿翻译。**

本轮沿用已完成生产部署的 SWQ AI Translation Pipeline 2026.12.18.2。维护者告知先前 HTTP 502 原因是反向代理选择不可达的 IPv6 上游，已改用动态 DNS 解析并设置 ipv6=off，保留 TLS 校验和 proxy_next_upstream off。维护者报告阿里云的 12 次无鉴权 /v1/models 测试均返回 HTTP 401。本轮通过真实 WordPress 翻译入口复验，未部署插件、重复 GLM-5.3 生产验收或调整网络服务。

## ZgoCloud 反向代理故障根因及修复验收

2026-12-18 首次 Sol 生产验收时，指定网关的生成请求与阿里云发出的独立无鉴权 `/v1/models` GET 均返回 HTTP 502，TLS 验证成功。该证据将故障范围定位到网关及其后端路径。原始失败及安全退出结果保留在 [命名及部署记录](ai-translation-pipeline-rename-deployment.md)。

维护者随后完成定向排查并确认间歇性 502 的根因。Nginx 上游 DNS 解析结果包含不可达的 IPv6 地址，当 Nginx 选择该地址发起连接时，上游无法正常访问，生成和模型列表接口均可能返回 502。具体修复由维护者在 ZgoCloud 网关执行并报告：

- 改用动态 DNS 解析，并设置 `ipv6=off`，令上游解析使用可达的 IPv4 地址。
- 保留上游 TLS 证书校验，保持认证连接的完整性。
- 保留 `proxy_next_upstream off`，避免代理层自动发起上游重试或切换。

| 连通性验收 | 修复前观察 | 修复后维护者报告 |
| --- | --- | --- |
| 发起位置 | 阿里云生产 WordPress 服务器 | 阿里云生产 WordPress 服务器 |
| 请求 | 无鉴权 `GET /v1/models` | 同一路径、无鉴权 GET，连续 12 次 |
| HTTP 结果 | 502 | 401（12/12） |
| 含义 | 网关上游连接失败 | 请求到达认证校验步骤，符合无鉴权请求预期 |

修复后 12 次探测的原始响应文件和 Nginx 配置未收录到仓库；上述根因、配置调整和次数依据维护者报告记录。随后 Codex 通过已配置的 WordPress 认证机制各执行一次真实 Sol 短文和代表性长文生成，两次均返回 HTTP 200、`gpt-6.2-sol`、`finish_reason=stop`，进一步确认真实生成链路恢复。整个故障排查与复验无需修改 MU Plugin 2026.12.18.2，也没有放宽单请求或完整性检查。

## 已部署候选和生产边界

- 当前正式文件 `/data/wwwroot/www.shuijingwanwq.com/wp-content/mu-plugins/swq-ai-translation-pipeline.php`
- 正式版本 2026.12.18.2，SHA-256 `16731135fa7bfebd6baee036857579ef07773b3cbc3fe353abba3e064ee84b88`
- 实际 WordPress 启动后验证类文件 ReflectionClass 路径和文件 SHA，通过 SlyTranslate 已有 REST 路由完成生成与保存。以 WWW 系统账号和现有 WordPress 管理员上下文调用，继续沿用后台认证机制。
- 两个阶段每篇文章各允许一次正文生成请求，标题刻意跳过翻译，源稿与目标稿均为 draft，禁止修改已有文章、发布或覆盖正式译文。记录范围仅含模型、生成参数、响应非认证元数据及测试正文；未读取或输出完整 API Key。
- 前轮生产部署与失败的 HTTP 502 验收记录见 [命名及部署记录](ai-translation-pipeline-rename-deployment.md)。

## 短文真实验收

复用既有中文草稿 ID 28359；预检确认其状态 draft、语言 zh、无英文译文以及源正文哈希仍匹配原先 830 字符基线。

| 项目 | 实际值 |
| --- | --- |
| 源文章 / 英文草稿 | 28359 / 28360 |
| 实际请求 endpoint | `https://openai-api.shuijingwanwq.com:8443/v1/chat/completions` |
| 请求 / 回复模型标识 | `gpt-6.2-sol` / `gpt-6.2-sol` |
| reasoning_effort / stream | high / false |
| max_completion_tokens | 31,058 |
| 正文尝试 / 实际发送 | 1 / 1 |
| HTTP / REST 状态 | 200 / 200 |
| 完成原因 | stop |
| API 耗时 | 6.450 秒 |
| 完整 REST 作业耗时 | 8.679 秒 |
| prompt_tokens / cached_prompt_tokens | 2,693 / 0 |
| completion_tokens / total_tokens | 276 / 2,969 |
| reasoning_tokens（接口报告） | 0 |
| 源正文 / 英文正文 | 830 / 1,210 字符 |
| 英文正文 SHA-256 | `f9bba263842c8142703f633b1076fe5ce561318754134e25696dfb1e4ebac919` |

15 项实际检查全部通过，包括一次模型生成、实际端点和响应模型、完整文本回复、新目标 draft、原源稿 draft 和内容不变、Polylang 双向关联、Gutenberg 区块、URL、代码和 Plaintext URL、无新增 utm_source=chatgpt.com、无内部 Token、非空英文正文、实际保存哈希一致。观察到标准 chat.completion 对象，唯一 index=0 的 assistant choice，无 refusal。

逐段对照原文与已保存英文正文：标题和两组说明保留 WordPress 配置检查、wp_remote_post()、原链接与联盟参数保留、记录检查结果以及人工确认后决定发布等全部语义。代码/预格式化区域与链接保持被要求保留的内容。没有发现漏译、重复或改变原意的实质差异。

英文验收草稿 [28360](https://admin.shuijingwanwq.com/wp-admin/post.php?post=28360&action=edit)。

## 长文真实验收

制作独立、非公开、虚构的 WordPress 技术翻译流程验收稿。源内容设计包含 16 个独立语义章节、92 个顶层区块及 3 个嵌套列表项、约 21,082 字符，包括多个连续普通段落和样式段落、长代码块、行内标识符、列表、表格、Code Block Pro 可翻译和纯机器 Plaintext、预格式化文字、图片 alt、短代码、绝对/相对 URL 和已有联盟、追踪查询参数。测试域名均为虚构的 example.test，未使用真实图片或调用代码示例。当前生产 trace 已观察到源草稿 ID 28361、保护载荷 14,097 字符、61 个映射保护项、max_completion_tokens=44,551 和请求计数 1。

长文实际结果如下。

| 项目 | 实际值 |
| --- | --- |
| 源文章 / 英文草稿 | 28361 / 28362 |
| 源正文 | 21,082 字符，38,656 字节 |
| 保护后的正文 | 14,070 字符（附尾部完整性标记后 14,097 字符） |
| 保护映射 / Paragraph Run / Plaintext / alt 区域 | 61 / 16 / 3 / 1 |
| 请求 / 回复模型标识 | gpt-6.2-sol / gpt-6.2-sol |
| 端点、reasoning_effort、stream | 指定真实 endpoint，high，false |
| max_completion_tokens | 44,551 |
| 正文尝试 / 实际发送 | 1 / 1 |
| HTTP / REST 状态 | 200 / 200 |
| 完成原因 | stop |
| API 耗时 | 94.629 秒 |
| 完整 REST 作业耗时 | 96.560 秒 |
| prompt_tokens / cached_prompt_tokens | 10,500 / 0 |
| completion_tokens / total_tokens | 7,687 / 18,187 |
| reasoning_tokens（接口报告，含于 completion_tokens） | 107 |
| 回复 content 字符 / 保存正文字符 | 37,139 / 44,168 |
| 源正文 SHA-256 | `d9a0a60730595fac6263d8cc1cd256757e37aea8be8a229651ff794a6c5e4954` |
| 英文正文 SHA-256 | `c706935ada452c3ecf127054d4dd01020c533d8c6b4f0615499f9a541b4bc8d9` |

23 项自动化检查全部通过，包括唯一实际生成请求、端点与模型标识、完整标准回复、源和目标草稿状态及源文不变、Polylang 双向关系、Gutenberg 签名、S01 至 S16 标题顺序、逻辑 URL 与原始查询参数、两块代码全文逐字一致、11 个行内代码、独立样式段落、Plaintext URL、Code Block Pro 自然语言及渲染 HTML 一致、机器 Plaintext 原块逐字相同、短代码、图片 src 及英文 alt、无注入 UTM、无内部 Token、非空英文正文、真实保存 SHA。模型回复正常结束，未触发第二次生成或跨供应商回退。

长文英文草稿 [28362](https://admin.shuijingwanwq.com/wp-admin/post.php?post=28362&action=edit)，中文源文 [28361](https://admin.shuijingwanwq.com/wp-admin/post.php?post=28361&action=edit)。

### 逐节语义审核

实际已保存全文提取后的英文可见正文约 5,150 词（不计预格式化块和重复序列化内容）。逐节对照原始长文和全部英文段落，另核验列表/表格、两个 Code Block Pro 区域、预格式化文本和图片 alt。具体结果：

| 章节 | 关注事实、条件与保留结果 |
| --- | --- |
| S01 | 演练站点为虚构；新建 draft、已存在的正式译文不覆盖；两次预算各对应短文和长文。 |
| S02 | 模型与端点联合核验、模型发现与生成的区别；600、5、12 秒及日志不记录认证值均保留。 |
| S03 | 原始正文 SHA、源改变时退出、Polylang 双向关系；示例 41001、41002 不变。 |
| S04 | Gutenberg 结构和可译信息分离、普通段落有限重排以及结构错配停止保存；wp_remote_post() 原样。 |
| S05 | 固定代码、转义和两种状态键保持准确；request_count=1、finish_reason=stop 的理由未改变。 |
| S06 | 相对/绝对/图片/代码链接均覆盖；affiliate、keep、v2、existing 的合法参数保留；拒绝新追踪字段。 |
| S07 | 相邻普通段落受限重排、特殊样式属性保持、保持条件与否定含义。 |
| S08 | Plaintext 自然语言与机器信息的区分、run_id 和逻辑/渲染 URL 一致；机器块原字节保留。 |
| S09 | 虚构图片流程图的用途和限定保留，caption、src、alt 均准确。 |
| S10 | 列表三项及四个状态值 draft、stop、failed、unverified 的对应关系完整，表格及短代码保持。 |
| S11 | 一次生成、共享推理/输出预算、stream=false、length 不可保存、high 和计数解释保持。 |
| S12 | 标准回复身份校验、拒绝及非最终内容退出；200/stop、200/length、429、503 四种情形完整。 |
| S13 | Token 数量和顺序复核、限定的可安全修复范围、逻辑链接校验和完整性要求均保留。 |
| S14 | 先验证再保存、draft、双向关联、64 位十六进制 SHA 比对及源文不变准确。 |
| S15 | 记录/复现/隔离/验证四阶段、网关 502 后先短文再长文、失败前置拦截准确。 |
| S16 | 官方标准价格和实际账单区分、推理不重复收费、API/作业两种时长区分及人工发布决策完整。 |

章节编号、对应关系、重要数字和否定/条件表达均符合原文；最后结论完整。自然语言段落、说明、表格和图像题注均有英文内容。可读 Plaintext 的中文说明译为 “Note: Verify the draft status before saving.”，原始 URL 及 run_id 原样；机器 Plaintext 的 build_number、endpoint、mode 三行原样；图像替代文字为 “Acceptance testing flowchart from the Chinese source to the English draft”。本次语义审阅未发现足以阻止上线的漏译、重复、事实更改或工程缺陷。

## 用量、成本与耗时

核对 [OpenAI GPT-6.2 Sol 官方模型定价](https://developers.openai.com/api/docs/models/gpt-6.2-sol)，标准文本每百万非缓存输入 tokens 2 美元，缓存输入 0.10 美元、输出 10 美元。本次均报告缓存输入 0，以下按公开标准输入/输出单价估算。未获网关实际计价、账单或可能的其他计费分类，估算不等于实际扣费。

| 指标 | 短文 | 长文 | 合计 |
| --- | ---: | ---: | ---: |
| 输入 tokens | 2,693 | 10,500 | 13,193 |
| 缓存输入 tokens | 0 | 0 | 0 |
| 完成 tokens | 276 | 7,687 | 7,963 |
| 推理 tokens（接口报告，已计入完成） | 0 | 107 | 107 |
| 总 tokens | 2,969 | 18,187 | 21,156 |
| 标准公开价格估算（USD） | 0.008146 | 0.097870 | 0.106016 |

两个作业均未触及计算出的完成预算，实际 API 时长低于配置的 600 秒客户端超时。真实长文的生成成本、速度和推理使用量仍可能因内容与上游状态发生变化。

## 最终状态复核及上线决定

生产 WordPress 启动后再次只读核对 14 项最终检查全部通过：生产新类实际文件、唯一 MU 入口、SHA 符合、无维护标记；短文和长文分别四篇源/英文文章状态均为 draft，语言和双向关联正确，源与目标正文 SHA-256 均与各自测试记录一致。两次实际生成均返回所选模型、HTTP 200 和 stop，没有 fallback 或重试。共 38 项阶段自动化断言通过，另加 14 项最终状态检查，且逐节语义审核通过。

**上线判断：GPT-6.2 Sol High 满足当前正式博客英文草稿翻译上线条件。** 此次验证覆盖短文及约 21,082 字符的代表性长文，保留现有人工审核、英文草稿保存和失败安全退出流程。更长的真实文章、网关实际计费及模型内部真实推理执行仍须按实际情况观察，接口报告的 reasoning_tokens 不代表独立验证了其内部推理过程。

本轮未重新部署 MU Plugin、未修改网络基础设施、未重复已通过的 GLM-5.3 真实验收、未覆盖或发布正式文章、未执行 Git commit/push。新英文目标草稿 28360、28362 均保留，长文中文源草稿 28361 保留，短文中文源 28359 未改变。

验收证据（本地临时文件）：
- `/tmp/swq-sol-short-retest.log` 和 `/tmp/swq-sol-long-retest.log`，仅记录验收文章内容及非认证元数据。
- `/tmp/swq-sol-long-fixture.html` 和 `/tmp/swq-sol-long-28362-en.html`，用于逐节文本与结构核查。
