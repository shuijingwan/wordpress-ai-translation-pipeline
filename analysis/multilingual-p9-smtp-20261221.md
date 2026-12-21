# P9 腾讯企业邮箱独立 SMTP 投递收尾

2026-12-21，基于 P9 checkpoint `ec98ff180adea9e1095232349c3d8399904a4d3d`。本轮仅改造 P9 通知传输，保留已有阻断事件、持久化、同篇重复阻断身份、有限重试、并发锁及原调度机制。生产邮件配置及 Postfix 保持原状。P6 的 ID 326 恢复为本轮独立授权的生产任务操作。

## 实际传输机制

`swq-multilingual-relations.php` 2026.12.21.4 使用现有 WordPress 打包的 PHPMailer / SMTP / Exception 类，为每次通知建立独立实例，直接通过腾讯企业邮箱 `smtp.exmail.qq.com:465` 的隐式 TLS（SMTPS）认证发送。用户、From、To 均为 `admin@shuijingwanwq.com`。启用 TLS 对端证书链及主机名验证、拒绝自签名证书，关闭 SMTP 调试和连接复用；连接与 SMTP 命令等待分别限制为 10 秒，整个 SMTP 事务包含多个阶段，并非固定十秒壁钟上限。UTF-8 纯文本。没有调用 `wp_mail`、修改其 hook、全局 PHPMailer、PHP sendmail_path 或现有邮件服务。没有 Postfix 回退。现有 `swq_ml_history_notice_email` 仍为明确启用开关，必须设置为批准的收件邮箱。未启用时无投递。邮件成功只记录 SMTP accepted，真实到达由维护者确认。

原事件状态及次数不变，明确失败保持三次有界尝试；独立保存 `smtp_configuration_error`、`smtp_failed` 等受控错误，不保存 SMTP 返回文本、密码、认证报文或 ErrorInfo，成功重试清除该失败原因。异常不确定仍为 uncertain，保护重复投递。新增明确 `--execute` 的一封真实 SMTP 试投递 CLI 命令，需 CLI 管理员权限，独立于翻译任务及通知启用开关；本轮未运行真实发送子命令。

## 安全密码入口

腾讯客户端专用密码由维护者本地保管。生产实际外部 Cron 为 root，PHP euid=0。密码文件 `/etc/swq-wordpress-p9/smtp-password`，其目录必须真实存在且 root:root 0700，文件必须为真实非符号链接文件、root:root 0600，PHP 检查当前有效 UID、文件和目录权限及非空的单行格式。密码不存入 WordPress、Git、环境变量、进程参数或请求/邮件日志。独立实例关闭调试，密码参数标记 PHP SensitiveParameter，发送结束清空实例密码引用。生产实际配置及密码文件的创建、写入仅在维护者后续独立授权的部署阶段执行。

维护者先正常 SSH 登录实际生产 root 终端，再执行下面一个完整 shell 命令。此命令读取 `/dev/tty` 的无回显输入，使用 Bash 内置 printf 写入同目录私有文件后原子替换；密码不会进入 shell 历史或外部命令 argv。

```bash
bash -c '
set +x
set -euo pipefail
umask 077
[[ $(id -u) -eq 0 ]] || exit 1
d=/etc/swq-wordpress-p9
[[ ! -L "$d" ]] || exit 1
install -d -m 0700 -o root -g root "$d"
IFS= read -r -s -p "腾讯企业邮箱客户端专用密码: " pw </dev/tty
printf "\n" >/dev/tty
[[ -n "$pw" && ${#pw} -le 1024 ]] || exit 1
tmp=$(mktemp "$d/.smtp-password.XXXXXX")
trap "rm -f -- \"\$tmp\"" EXIT
printf "%s" "$pw" > "$tmp"
unset pw
chmod 0600 "$tmp"
chown root:root "$tmp"
mv -fT -- "$tmp" "$d/smtp-password"
trap - EXIT
stat -c "%a %U:%G %n" "$d" "$d/smtp-password"
'
```

密码不是命令的一部分，只在提示出现后输入。命令最后仅输出文件权限、所有者和路径。收到生产部署、真实测试邮件独立授权后，在原用户 1 的正式 WP-CLI 上执行：

```bash
/usr/local/php/bin/php /usr/local/bin/wp --allow-root \
  --path=/data/wwwroot/www.shuijingwanwq.com \
  --url=https://www.shuijingwanwq.com --user=1 \
  swq multilingual history-notice-test --execute
```

得到 accepted 只表明 SMTP 接受；由维护者确认实际收到邮件，再正式启用 `swq_ml_history_notice_email=admin@shuijingwanwq.com`。不使用历史 Postfix 队列，不启动服务，不修改其他邮件行为。本轮不执行上述命令。

## 验证证据

阿里云生产实际 PHP 8.5.12 / OpenSSL 1.1.1k FIPS 进程只读连通探测，`smtp.exmail.qq.com:465` DNS、TCP、TLS 建立，开启 CA 与 hostname 校验，TLS1.3 / TLS_AES_256_GCM_SHA384，约 98ms，证书 `*.exmail.qq.com`、DigiCert 颁发、2027-02-04 到期。未发送任何 SMTP AUTH/MAIL/RCPT/DATA 命令，正式账户密码与实际收件仍待真实验收。

全新回环 TLS 模拟服务使用临时测试 CA/证书及虚构凭据，真实 WordPress 自带 PHPMailer 实测 SSL/TLS 成功、认证失败、CA 不可信、主机名不匹配；不可信连接在实际认证及 DATA 之前失败，实际成功场景验证 SMTP sender、recipient、AUTH 和消息。密码文件 0600/目录0700、缺失、符号链接、权限不安全、无效换行及 SensitiveParameter 脱敏均验证；WordPress 全局邮件实例保持原身份。真实 WordPress P9 隔离回归、普通 wp_mail、P8 四语政策排除及同意控制回归继续通过。所有本地请求及邮件仅为模拟或回环。最终工程 checkpoint、生产最新 P6 状态、SHA、部署及恢复方案见 `tmp/p9-smtp-audit/P9-production-deployment-checkpoint-20261221.md`。
