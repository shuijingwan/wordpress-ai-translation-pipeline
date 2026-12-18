# MU Plugin 供应商无关命名与生产部署记录

日期 2026-12-18（Asia/Shanghai）。**当前阶段 — 已获授权并完成生产部署。** 旧文件备份、单文件原子切换、文件验证及真实 WordPress 加载检查均已完成。GLM-5.3 真实验收通过，GPT-6.2 Sol High 因目标网关返回 HTTP 502 安全退出。

## 1. 候选身份与精确修改范围

| 项目 | 值 |
| --- | --- |
| 已验收旧名版本 | 2026.12.18.1 |
| 已验收旧名 SHA-256 | `3e9e37f84d5ef82e8590f35934b818bfc96c15f7cb74c25ec661eaa6b4deca32` |
| 新版本 | 2026.12.18.2 |
| 新 SHA-256 | `16731135fa7bfebd6baee036857579ef07773b3cbc3fe353abba3e064ee84b88` |
| 正式维护文件 | `/home/wangqiang/code/wordpress-ai-translation-pipeline/swq-ai-translation-pipeline.php` |

重命名前按 SHA-256 验证候选身份。将已验收文件保存在本地临时路径 `/tmp/swq-ai-translation-accepted.m2puD1.php` 用于逐字比较。对原候选应用下列六项文字替换后，与正式新文件完整字节一致。

- 插件名称改为 SWQ AI Translation Pipeline；描述更新为 GLM-5.3 与 GPT-6.2 Sol High 的多供应商整篇翻译、保护、验证、精确保存及 Polylang 媒体同步。
- 版本由 2026.12.18.1 更新至 2026.12.18.2。
- 类名 `SWQ_GLM52_Translation_Tuning` 更名为 `SWQ_AI_Translation_Pipeline`（两处，定义与 boot）。
- 公共 HTTP 回调 `tune_glm52_request` 更名为 `tune_model_request`（两处，注册与定义）。
- 公共响应回调 `guard_glm53_response` 更名为 `guard_model_response`（两处，注册与定义）。

当前源码及生产 MU Plugin、插件、主题 PHP/Shell 文件名引用搜索未找到外部调用旧类名、旧回调及旧正式 MU 文件名的其他代码。保留确实针对 GLM 的方法和现有操作性诊断文件路径 `/tmp/swq-glm53-*`，避免中断已有诊断读取方式。四个 hook、优先级、实际调用逻辑、供应商参数和所有质量保护机制字节等价。无旧正式文件兼容转发。

同步调整当前 README、DEVELOPMENT-BASELINE.md 的现行入口说明、七个当前根目录测试、现行特色图片媒体测试及其测试 Shell 包装脚本。包装脚本校验新维护文件并执行当前媒体测试，历史快照独立语法检查。历史分析记录、sources、archive、历史候选及对应历史测试路径保持原样。

## 2. 测试

前轮已验收 12 次测试、752 PASS（原有 347、新增 405）；核对了之前日志 `/tmp/swq-openai-sol-regression.xfDohd/` 的逐文件 PASS 计数和前轮候选 SHA。

本轮只修改取件路径、等价标识符和维护说明。所有受影响的测试重新执行，共 723 PASS。

| 测试 | PASS |
| --- | ---: |
| adjacent-token-repair | 22 |
| field-assistant-validation | 16 |
| GLM-5.3 migration | 70 |
| OpenAI Sol | 405 |
| Paragraph Run | 78 |
| tail-struct-token-repair | 32 |
| Token validation | 13 |
| GLM-5.3 workflow | 25 |
| featured-image-media-sync（通过已更新 Shell 脚本） | 62 |

其余三个加载历史候选/快照的测试合计 29 项 PASS 已在前轮核实，本轮输入和断言无变化。正式 MU Plugin、受影响 PHP 测试以及脚本覆盖的历史源码语法检查均通过；`git diff --check` 通过。重新运行日志存放于 `/tmp/swq-ai-rename-tests.es6jYe/`。

## 3. 生产只读基线及加载链

服务器 SSH 别名 aliyun，WordPress 根目录 `/data/wwwroot/www.shuijingwanwq.com`。

| 项目 | 生产实际值 |
| --- | --- |
| WordPress | 7.2 |
| PHP CLI | 8.5.12（/usr/local/php/bin/php） |
| WP-CLI | 2.12.0 |
| SlyTranslate | 1.11.4 |
| ANY LLM（Ultimate AI Connector） | 2.2.1 |
| Polylang | 3.9.3 |
| 原 MU 版本 | 2026.11.11.1 |
| 原 MU 文件 SHA-256 | `426857efa513e872ddfc8b75a03cd6107887126baebba9278ee8c739fd9b9021` |
| 原 MU 元数据 | root:root，0644 |
| MU 目录元数据 | www:www，0755 |

实际原生产 SHA 与前轮 GLM-5.3 基线相符。确认 SlyTranslate 仍使用 model ID dropdown value、`with_model_slug_override()`、`translate_text_raw()`、`using_model_preference()`、`generate_text()`，实际路由 `/ai-translate/v1/ai-translate/translate-content/run` 具有现有翻译能力权限回调；priority 1 reasoning-only 响应整形仍存在。实际 `prepare_single()`、`apply_single()` 继续调用适配器。ANY LLM 2.2.1 的动态 provider、每 endpoint URL 与 fallback 顺序函数存在。生产版本与前轮 1.9.0 本地 SlyTranslate 快照有差异，因此进一步实测真实 REST 作业。公开 main 分支中的 OrderedProviderTransporter 文件在生产 2.2.1 中不存在，实际 fallback 行为以当前安装源码、生成防护及真实观察为依据。

WordPress `wp_get_mu_plugins()` 仅枚举 MU 目录顶层以 `.php` 结尾的文件，排序后由 wp-settings.php 的 include_once 加载。改名导致相对于 swq-blocked-posts-404.php 的排序位置前移，该插件的 hooks 与新翻译类无引用。确认不存在新名文件或既有维护标记。PHP-FPM 使用 /dev/shm/php-cgi.sock，本次通过服务现有 status 接口读取聚合活跃/空闲进程与队列长度，避免输出任何请求 URI 或认证信息。

## 4. 已获授权的生产切换

用户于 AGENTS.md 部署检查点后明确授权现在执行生产部署及有界验收。生产永久备份位于 MU 自动加载目录和 WordPress 根目录之外。

```text
/root/swq-mu-plugin-backups/swq-glm52-translation-tuning.php.20261218T175527+0800.3092544.bak
```

备份原始 SHA 与原生产文件一致，root:root 0644，目录 root:root 0700。备份及暂存候选语法检查通过。首次部署执行脚本因远程 Python 3.6 缺少 subprocess text 参数和 Path.unlink missing_ok 参数而在开启维护门之前退出，生产旧文件未被替换。修正本地执行脚本后复用同一已校验备份，验证并删除初次失败留下的非 PHP 暂存文件。

第二次执行按以下顺序成功完成。

1. 验证候选及生产基线、目录、权限与旧文件备份。
2. 在 MU 目录以非 .php 后缀暂存新候选；先进行 SHA、语法和权限核验，不触发自动加载。
3. 读取 PHP-FPM 状态接口，确认 1 个活跃进程为状态查询自身、5 个空闲进程、队列为 0、无其他 PHP CLI 进程。
4. 原子创建短暂的 WordPress .maintenance 标记，连续核实两个无其他活跃请求的样本。
5. 原子替换原路径内容，再原子重命名到正式新文件。各步骤均只有一个完整有效 PHP 入口。
6. 核对新文件 SHA、PHP 语法、root:root 0644、关键类及 hooks、原文件名不存在；移除此次维护标记。

维护门开启 2026-12-18 17:56:31.566847 +08:00，关闭 17:56:32.024065 +08:00，约 0.457 秒。未重启或更改 PHP-FPM、Nginx、Redis、DNS 或任何网络基础设施。

生产现行文件

```text
/data/wwwroot/www.shuijingwanwq.com/wp-content/mu-plugins/swq-ai-translation-pipeline.php
```

生产 SHA-256 与本地新候选完全一致 `16731135fa7bfebd6baee036857579ef07773b3cbc3fe353abba3e064ee84b88`。原名已不存在。

## 5. 实际 WordPress 加载及有界验收

在生产 WordPress 真实启动流程中，以 WP-CLI 分别使用 root 检查和 www 服务用户/现有管理员身份预检。两次均确认新类的 ReflectionClass 文件路径指向正式文件，新文件确实出现在 included files 和 MU 自动加载列表中，旧类和旧入口均不存在，四个钩子名称及优先级完全一致，实际 SlyTranslate runtime、AI Client、Polylang、REST 路由可用。因服务器 /dev/stdin 不适用于 WP-CLI eval-file，切换到 WP-CLI eval 命令执行同等检查。

验收在 www OS 用户下通过现有 WordPress 管理员身份与 REST 接入完成，仅新建具明确验收标识的中文 draft 测试文章。每个模型至多一条正文生成请求；标题保持原样以控制代价，跳过额外字段。每项测试设置保存前保护，禁止非 draft 文章或已有文章写入，并使用 HTTP 发送前额外计数限制。没有读取、输出或复制已配置的 API Key；只记录允许的模型、请求参数、响应元数据和测试文章检查结果。

### GLM-5.3 实际结果

- 中文草稿 28357、英文草稿 28358。REST 200，正文生成尝试及实际发送均为 1，实际智谱 endpoint 匹配，响应 model=glm-5.3，reasoning_effort=high，stream=false，max_tokens=131072，finish_reason=stop。
- prompt_tokens=2401，completion_tokens=279，total_tokens=2680；服务方返回 reasoning_tokens=0。HTTP 耗时 2.664 秒，完整 REST 作业耗时 5.301 秒。
- 中文正文 830 字符，英文正文 1222 字符，目标正文 SHA-256 `bb804d8c78288a34c7904d21ef9df6ac327ff39f3488e738587aee8304d830b4`。
- 15 项实际检查全部通过：单请求、端点/模型、完整回复、源/目标 draft、源正文未改、Polylang 双向关联、Gutenberg 签名、精确链接、代码、Plaintext URL、无注入 UTM、无内部 Token、非空英文正文及实际精确保存 SHA。

### GPT-6.2 Sol High 实际结果

- 中文草稿 28359，中文正文 830 字符。通过真实 SlyTranslate REST 入口确认实际 HTTP 生成地址为指定 OpenAI 入口，发送模型 gpt-6.2-sol，reasoning_effort=high、stream=false、max_completion_tokens=31058，并且请求含正文尾部标记。正文生成尝试及实际发送各 1 次。
- 目标 HTTPS 网关在 0.447 秒后返回 HTTP 502；无标准 Chat Completion、response model、finish_reason 或 usage 元数据。此次无法确认底层上游模型实际执行、Token 消耗/费用及英文正文质量。完整作业耗时 1.952 秒，REST 503，错误码 prompt_network_error。
- 安全失败检查通过。生产 trace 确认请求计数 1，body raw 结果 WP_Error，未执行 apply，也未尝试 fallback。未创建英文目标译文；源草稿保持 draft，内容 SHA-256 `85fb542ce655aa2aebd75c8ebd64a43748b07184fea0c4958d3e82820c90d2a5` 保持一致。
- 随后由生产服务器独立执行不附加认证且不生成内容的 HTTPS GET `https://openai-api.shuijingwanwq.com:8443/v1/models`。同样返回 HTTP 502，TLS 验证结果 0（成功），连接 0.140791 秒，总耗时 0.430677 秒。故障也发生在生成 API 参数之外，当前证据指向 HTTPS 网关或其后端服务异常；尚未定位网关内部具体 502 原因。没有进行再次生成或网络基础设施修改。
- 管理员可在网关恢复后打开 [专用中文草稿 28359](https://admin.shuijingwanwq.com/wp-admin/post.php?post=28359&action=edit)，使用已配置的 GPT-6.2 Sol 选择同一个整篇翻译入口验证。现有译文为空，建议仍跳过标题翻译并仅创建英文草稿。

## 6. 最终状态、上线判断和剩余风险

生产最终再次检查项目：

- 正式新 MU 文件 SHA 与候选一致，PHP 语法通过，root:root 0644，唯一入口确认。旧文件备份 SHA 仍为原生产 SHA。维护标记已移除。
- WordPress www 用户 CLI 环境复核了真实类文件、唯一入口；三个验收文章状态均为 draft。GLM 中文 28357/英文 28358 双向关联和保存内容哈希一致，Sol 中文 28359 未发生任何正文变更且没有英文目标。
- 未读取、复制或输出已配置的 API Key。真实生成合计两个受限尝试（每个模型一次），一个成功，一个 HTTP 502 安全退出。没有自动发布、覆盖正式译文、删除测试文章、再次生成、提交或 push。三个草稿保留供维护者审阅。
- **GLM-5.3 可继续用于正式博客翻译。** 安装态 GLM-5.3 的真实生成和保存通过，未发现既有生产能力回归，故保留已部署的新文件名及代码。
- **GPT-6.2 Sol 尚不可用于正式博客翻译。** 目标端点当前返回 502，待维护者或网关维护方恢复服务后使用专用草稿重新验证实际响应、Token 用量、英文草稿、Polylang 关联和正文完整性。没有降低任何原有保护。由于用户要求本轮不重复生成、不更改网络基础设施，未再进行付费请求或网络服务修复。
- GPT 实际长文延迟、输出预算、语义质量及网关返回标准字段仍待验证。本次 GLM 短文验收的 15 项检查均成功，但实际长文费用及耗时仍随文章和上游服务状态变化。
