# P9 历史翻译阻断邮件通知

2026-12-21。基于 P8 正式 checkpoint `84c8bcda432ed9d53119fcf6f9ecb51119639bb9`。本轮从生产只读下载两份共享 MU Plugin，实际 SHA-256 分别为 `a679044fe79cf361eca48250bd001b881752c61a298675359821c91125aa2c7a`（翻译流水线）与 `2c150322af40936f5160f79789100954d5be54075fb4ed200479ada552fbc4a7`（多语言关系），与该基线逐字一致。未合入历史未部署补丁。

## 邮件通路实际情况

WordPress 已有原生 `wp_mail`，PHP CLI `sendmail_path=/usr/sbin/sendmail -t -i` 指向已安装 Postfix 3.5.8。现有 WordPress 管理员邮箱与用户建议的隐私联系邮箱不同，未发现活动 SMTP 插件、相关数据库配置或 WPCode 邮件配置。Postfix inactive，未发现 SMTP listener，`relayhost` 空、SMTP SASL 认证关闭，邮件日志为空。实际 `maildrop` 目录有 1,489 个文件；其他 `deferred`、`active`、`incoming`、`hold` 目录文件数为零。没有足够证据确认现有路径可投递到 `admin@shuijingwanwq.com`。邮件接口接受、进入本地队列和真实收件需要分别验证。后续如选择复用现有 Postfix，先核实积压队列的安全处理及已有可用的认证 SMTP 中继、TLS 和授权发件身份，再经独立授权配置与试投递；不得直接启动服务导致积压邮件意外外发。维护者收到专门测试邮件以后才启用通知收件人。也可按维护者已拥有的可用邮件服务配置 WordPress 原生邮件传输。无需引入外部监控、代理或新建常驻服务，本轮未修改任何生产邮件系统。

## 工程实现

`swq-ai-translation-pipeline.php` 2026.12.21.2 仅对历史原生 Job 的错误结果持久化实际 `WP_Error` code。既有模型、请求回执、正文保护、错误判定及其他任务行为均保留。旧回执若没有底层 code，仅针对准确匹配的既有 URL/markup 错误消息识别代码，未知则明确说明缺失。通知只携带实际代码及受控的简要解释，不携带原始模型响应或传输错误消息。

`swq-multilingual-relations.php` 2026.12.21.3 在实际阻断状态持久化成功后创建独立的通知事件；`history_tick` 处于 blocked 时在原提前返回之前核查；正式 pause/resume 离开 blocked 状态之前也核查。每次新阻断用 UUID 标识状态转换，事件键结合原 plan、语言、cursor、Job 和 error 身份生成，旧阻断也可稳定识别。同篇文章同一秒独立发生新阻断仍可区分。每事件一条非自动加载的 `swq_ml_history_notice_event_<sha256>` option，包含最小必要的中文源文信息、进度、时间、诊断、状态及尝试次数。无需新表。使用现有 WordPress Cron 单次钩子 `swq_ml_history_block_notice` 以及已有外部 CLI Cron，网络发送与翻译锁分离。每事件非阻塞 MySQL advisory lock 避免重复并发投递。`wp_mail` 沿用已配置通路；如 PHPMailer 使用 SMTP，只对该次发送的超时设置限制为 5 秒的连接/命令等待并在结束时还原。优先采用本机快速提交、MTA 异步中继，单次邮件网络过程不占用翻译全局锁。生产外部 Cron 本身仍串行，SMTP 整个事务耗时包含各个命令阶段；这不是一个全流程 5 秒壁钟上限。

已启用时，每次阻断最多三次提交。首次失败后的等待为 5 分钟，第二次失败后的等待为 15 分钟，受现有五分钟 Cron 调度边界影响。`pending`、`sending`、`accepted`、`exhausted`、`uncertain` 独立于 P6 状态。只有明确 `wp_mail=false` 的结果自动有限重试，`wp_mail=true` 记录 accepted 表示传输通路接受，非收件确认。进程中断或无法确定提交结果时保留 uncertain，避免盲目重发。已接受、已耗尽、结果不确定的事件不再自动重发。发送前持久化 claim 和后续检查事件，成功或终止后清理该事件的后续 Cron。恢复后再次阻断创建新事件。禁用/尚未配置收件人时不安排投递，通过非自动加载 option `swq_ml_history_notice_email` 设置正式通知邮箱；此通路可独立启用，原历史任务不依赖它。事件日志保留用于审计和去重。

## 生产候选与部署边界

仅两份已存在的共享 MU Plugin 为生产候选。部署前进行 SHA 核验、原文件和精确通知配置备份、现有互斥锁安全边界确认及生产语法检查；无 P8 文件改造。实际将何时设置收件人依赖真实邮件通路和独立生产授权。详见本轮 `tmp/p9-audit/P9-production-deployment-checkpoint-20261221.md`（含最终 SHA-256、实际隔离回归证据、P6 最终状态、备份与定向回退方案）。本轮未部署、未调整生产邮件设置、未触发或恢复 P6、未执行真实付费模型请求或发送真实邮件，P8 维持正式关闭。

## 验收结果

最终两份候选以 SHA 清单逐字复制至真实本地四语 WordPress fixture。P9 原生集成与新 PHP 进程复核共 51 项断言通过（另有两个汇总 PASS），包括正常发布无邮件、真实 URL 错误、单次事件、同一源再次阻断、明确失败三次有限重试、过早/重复调用、并发锁、恢复重试、发送中断 uncertain、第四语言原有 blocked 与旧回执、PHPMailer 超时限定和原设置恢复、四语 P8 政策脚本排除及普通文章保留。真实本地 MySQL 与 WordPress、Polylang、SlyTranslate、WPCode、Series、Yoast 组成测试环境；模型、HTTP 和邮件请求均拦截或模拟。P6 历史发布/恢复与 Cron 缓存测试、P7 新增自动化及 12 标签/24 目标优先调度、四语言扩展回归通过（包含 P1 的 142 项真实集成检查）；原 Sol 单元测试通过；P8 同意控制 10 项及上述四语政策守卫通过。证据保留在 `tmp/p9-audit/`，P8 七个正式候选 SHA 全部一致。

生产开始快照北京时间 21:23:37，P6 running、cursor 62、remaining 1513、next_source 326、Job `p6ec0xz0mjgq`。结束快照 21:41:36，P6 自然 blocked（21:25:57），原生 Job completed/failed=1，实际错误为 `One or more original URLs or query parameters changed during translation.`；依据保存消息可对应共享严格 URL 校验错误 `swq_openai_url_drift`。本轮未进一步诊断原文或模型输出。cursor 62、remaining 1513，最后完成 322→28577。原 plan、全部顺序、62 条原发布记录及起始 222 条付费回执全部逐项完整保留，结束 225 条回执。现有周期 Cron、源码 SHA、邮件配置、P8 原生隐私选项、WPCode cache 与政策关系身份核对一致。P6 由原流程自然执行，本轮未干预。
