# 历史翻译连接失败与回执恢复

适用于流水线 `2026.12.28.1` 起的历史文章，在原生队列内按语言、计划、源文章和实际请求体区分请求。现有模型、提示词、历史顺序和外部 Cron 周期保持不变。

## 如何判定

`sent` 记录的是进入传输前的持久化预约。只有写入和回读都成功，当前进程才能继续。尝试 ID 每次更新，写入使用数据库唯一键和旧值逐字节条件比较。响应、失败诊断或新预约都不能覆盖其他进程已经改变的记录。

WordPress 在返回传输级 `WP_Error` 时会跳过 `http_response`。因此，在取得预约的请求中同时观察 `http_api_curl`、`requests-curl.after_send` 和 `http_api_debug`。Requests 遇到写入错误或解码错误可能再次执行 POST，流水线在首次返回这两类错误时中止该路径。诊断只保留时间、尝试 ID、数值错误、连接与传输计数及分类。不要把请求头、提示词、原始错误消息或响应正文写进运维日志。

| 情况 | 处理 |
| --- | --- |
| 已收到并保存的 200 | 复用原响应，再次执行模型与内容校验，跳过 usage 记账 |
| 直连、首次和最终 cURL 结果均为 6 或均为 7，端点与 WordPress 错误相符，连接、重定向、代理、请求、响应和传输计数完整且为零 | 保存 `failures`。仅在历史文章保存前的单元翻译中，允许相同原生任务约 60 秒、180 秒后各重试一次。实际执行取决于正常 Cron 的下一次唤醒 |
| 28、TLS、部分响应、代理、证据缺失、写入失败、旧 `sent` 或进程意外中止 | 不自动重放。未核实的相同请求仍会被拦截 |
| 无 usage 和 choices 的明确 429 | 保留原有显式恢复时的一次重试及 `prior_rejection`。旧连接专项授权不能用于再次提交 |
| 其他 HTTP 错误或连接重试耗尽 | 保留回执，并通过原生失败、历史阻断和既有通知流程处理 |

退避期间原生任务保留队首位置。处理器通过已有单次 worker 事件重新投递，定期协调器仍能发现缺失的事件。不在进程内等待，不新建任务系统。重试前检查原生任务、完整源文、语言组、此前各次请求的顺序和响应摘要。目标已存在或待恢复请求发生变化时停止。

## 缺少传输证据的旧版正文回执

此命令只供有管理和发布权限的 CLI 操作员处理**单次明确授权**的旧格式正文连接失败。只接受原生任务中的同端点 cURL 7 诊断。务必逐项核实以下条件。

1. 在正式共享 Cron 锁下复核原阻断、原生任务已结束、无其他 worker、无已发布或部分目标，以及源文、分组和通知事件的身份。备份原始任务、回执和脱敏日志证据。
2. 在断网环境用相同源码和原文重建实际 POST 字节。核对原模型及参数，依次匹配全部请求键。回执键后缀为 `hash('sha256', serialize([$plan, $source_id, $target, $body]))`。请求体摘要直接对最终请求字节计算。任务与回执摘要对 PHP 序列化字节计算。核对先前 200 的完整响应可复用。
3. 复核没有其他有效响应和在途请求。旧 cURL 错误文本无法排除下层已执行过一次 POST。取得该请求可能重复计费的明确授权，并固化已核验的证据摘要。无法确认请求身份时停止。
4. 仅在端点连接正常时使用下列命令。在同一锁内先确认审核已持久化且原任务仍阻断，再调用已有恢复命令一次。使用受控的站点路径、URL 和操作员身份。

```sh
wp swq multilingual history-review-connection \
  --target="$target" --source="$id" --plan="$plan" --source-hash="$source_hash" \
  --job="$failed_job" --job-sha256="$job_sha" \
  --receipt="$full_option_name" --receipt-sha256="$original_receipt_sha" \
  --request-sha256="$body_sha" --prior="$ordered_prior_option_names" \
  --evidence-sha256="$audit_sha" --accept-possible-charge
wp swq multilingual history-run resume --target="$target"
```

`--prior` 按顺序列出该正文之前的完整 200 回执选项名，用逗号分隔。没有前置请求时可省略。审核选项 `swq_ml_history_review_*` 是只写入一次的批准记录。命令不会发起模型请求。消费的唯一依据是原请求回执的 `review` 字段。它与新尝试在同一个条件更新中持久化，保留初始记录、审核摘要、消费时间和新任务 ID。审核后若 worker 在发送前退出，仍视作已消费。再次出现传输错误时，禁止自动或人工重复消费。

恢复后检查原任务未变、前置回执原样复用、正文唯一消费、正式发布和 FIFO 推进。代码回滚只替换已核验的插件文件。不得回滚真实请求、批准记录、已消费状态、译文或计划。

## 离线验证

在断网的新隔离库中按 P1 准备好 WordPress、Polylang、SlyTranslate、Connector 和本次 MU 插件后运行 `php tests/translation-network-integration.php /tmp/path/to/marked-fixture`。套件需要 PHP 的 cURL 与 MySQL 扩展。连接拒绝案例仅对回环端口执行 connect-only，其他结果由模拟传输提供。另在独立新库运行历史发布、调度、自动翻译和通知重启测试，确认已部署的 WordPress 与 Requests 仍提供上述钩子。
