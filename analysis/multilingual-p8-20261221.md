# P8 博客共享隐私管理工程收口

2026-12-21，工程候选基于正式 P8 只读审计 `tmp/p8-privacy-audit/P8-privacy-readonly-audit-20261221.md`。阶段为等待部署授权。正式模型和翻译流水线保持既有版本。当前仓库负责博客的 WordPress 配置候选、核验和维护，Go 项目工作区严格只读。

## 1. P6 独立阻断

真实生产原计划 `11212c0955bec1e6e0f4ce86c5fbcde1d92d4530d61f0b3cf41ef2c93efe362a`，cursor/completed 46，remaining 1529，原生 job `reh0lqmo0gtm` 已处理一项、成功 0、失败 1。中文 236《4月初大约两周左右时间的面试题汇总！》源身份 `fbcd61b0ed48d628acdbebaf2d87b21c666002615144aae1e2a6c18ac0497921` 与任务一致。真实 API 三个响应均 HTTP 200、finish_reason stop；日志确认 `gpt-6.2-sol / xhigh / 128000 / stream=false`，标题、摘要验证通过，正文 `swq_openai_url_drift`。历史消耗合计 27,745 tokens，流水线估算 $0.184479。

第 57 个实际解析区块 `core/paragraph` 中 `3、<!-- 将[img]http://www.leshisz.com/themes/default/images/index/ad/ad-stay-tuned.png[/img]替换为<img alt="敬请期待" src="http://www.leshisz.com/themes/default/images/index/ad/ad-stay-tuned.png" height="288" width="500"></img>，UBB代码 -->` 为 HTML/UBB 示例与解释混写。正式 URL 校验提取到 `http://www.leshisz.com/themes/default/images/index/ad/ad-stay-tuned.png[/img]替换为&lt;img`，日语响应对应 `...[/img]を&lt;img`，故拒绝。保护 token、段落、明文、markup 校验均通过。将 `[img]...[/img]` 和 `<img ...></img>` 分别标为行内代码，保留“替换为”等正文解释，经过真实 WordPress parser 和现有 pipeline 验证；保护映射从 9 项变 11 项，正文 block count 不变，原样例完全保护且正常解释仍可翻译。该人工处理说明已发送给维护者。正式文章 https://www.shuijingwanwq.com/2014/04/21/236/ ，后台 https://www.shuijingwanwq.com/wp-admin/post.php?post=236&action=edit 。未改变生产内容、任务和付费回执。17:44:35 的最终只读快照再次确认仍为 BLOCKED，cursor 46、原 plan 和 job 不变。收到用户手动保存及明确恢复确认后，再核实新源身份并通过正式机制恢复原 cursor。

## 2. 本地候选

`site-privacy/analytics-consent.html` 为唯一维护的共享 WPCode 17917 控制器，由 Go 候选 SHA `083ed6b68c568cc3b2b6c7126ad6398b4aed3b5c78c3214de063a6ae92d74900` 的已批准策略适配而来。Go 的候选此前已隔离验证，本次未修改 Go 仓库或重复部署。维护位置及执行合同见 `site-privacy/README.md`。

- 17917 保留 HTML/header/priority10、auto-insert 及原条件规则，名称改为 GA4 与百度统计隐私同意控制；17860 保留原代码、类型和条件，正式上线时停用其独立运行；18205 原 AdSense 完整保持。
- GA4 初始 analytics_storage denied 且 ga-disable，等待官方 CMP readiness、TCF 已完成选择和真实 analytics update 一致时仅初始化一次。真实非适用且无先前适用选择、无强制消息、无冲突 update 时采用批准的地区默认策略，通过 default 而非伪造用户 update。未知、未配置、失败、未完成选择保持暂停。原 Go 显式 `allow_google_signals=false`、`allow_ad_personalization_signals=false` 保留。
- 百度独立检查完成选择及 Publisher 1/8 双 true，使用实际 `_setAutoTracking`。初次未授权无 hm.js；撤回、失败和过时回调暂停；重复有效选择不产生无必要的停止/启用切换。两 provider 仅装载一次，撤回界面打开时立即暂停，旧 tcloaded 决策不能重新启用。普通 WordPress 文档导航重新评估状态，不维护 Go SPA 专用路由。
- 三语政策候选 `site-privacy/policies/{zh,en,ja}.html` 使用现代 Gutenberg 核心段落、标题以及原生 HTML 隐私选择按钮；实际 ID 8034/20110/28423、现有标题、URL、语言身份、历史 zh/ja 翻译组保留，英文归入同组。页脚导航保持原菜单，只新增必要链接及统一选择入口。真实邮箱使用网站已公开的 `shuijingwanwq@gmail.com`。实际站内 PVC 读取显示 1 小时重复计数周期、REST 计数及 Cookie 存储；如实披露，现有站内计数逻辑维持。GA4 相同属性此前 2026-12-20 核对详细事件 2 月、用户 14 月、重置开启；百度报告此前默认 1 年，个人信息处理按实际政策。公开三语候选列明历史核对日期，部署前核实外部配置一致。源站日志每日轮转、五份归档来自 P8 实盘证据。政策不声称通过法律合规验收，不增加虚构的联系表单、评论提交或第三方处理。
- `tools/site-privacy-config.php` 和 `site-privacy/production-manifest.json` 为拟生产配置操作。通过 native WPCode/WordPress/Polylang API 精确验证原状态、私有备份、应用、断点保护和恢复；原组 term ID 保留验证。配置变更并无 MU plugin / 正式 pipeline 文件部署。生产状态不得由本地 seed 脚本修改。

## 3. 隔离验收结果

在单独本地 MySQL `swq-p8-mysql` 回环 32788、Redis `swq-p8-redis` 回环 32789、真实 WordPress 7.2/Polylang 3.9.3/WPCode 2.4.3/W3TC 2.11.1/TMS 1.1.0/SlyTranslate 1.11.4/Yoast 29.1/Twenty Twenty-Five 及原 W3TC 多域名修复插件中验证。两个测试容器与生产完全隔离。PHP 初始缺少 Redis 扩展的 igbinary 依赖，已补用本地已下载扩展并重新验证 `class_exists(Redis)` 和 `wp_using_ext_object_cache()` 真值。确认 Redis DB1 16 个页面缓存键、DB2 607 个对象缓存键，15 个独立 URL 各双请求 HTTP 200、缓存 HTML 完全一致，四语普通首页及文章各一个共享 controller、一个 ads loader、无旧统计 loader，三语隐私页面含选择按钮及三语 hreflang。四语 WordPress embed 均零 controller/广告/统计。使用两个不同模拟 CMP Cookie，以真实 W3TC Redis 复用四个语言首页同一 cache key 和 creation time，内容字节一致、Cookie 值不反射。CDN 通过同一共享缓存 HTML 在隔离浏览器回放模拟，生产 CDN 无变更。

`tests/p8-privacy-consent-test.js` 10/10 PASS。真实 HTML 与真实 GA4、百度及百度 UrlChangeTracker 静态 JS 在临时 Chrome 内存回放，强制不可达代理、DNS 阻断、禁用 Service Worker、Fetch 拦截所有请求。27 个案例 110 项检查全部完成，加 3 个长撤回和独立百度授权案例 12 项检查通过。首次、未知、未配置、拒绝均无统计 tag/collect/Cookie；真实模拟的 GA4 单独授权、单 Publisher 用途、双用途、Baidu 单独授权、真实 NOT_APPLICABLE 地区默认、已经拒绝的独立新文档和撤回/重授权。三语桌面和移动及第四语言实际 provider 加载。每个互动文档恰一次主 GA4 `analytics.google.com` page_view、一次百度 `hm.gif et=0`、一条 GA config。Google 自身同时出现辅助 `www.google.com` 与 DoubleClick 请求，全部拦截。撤回后测试实际已加载 provider 的新事件、交互、页面地址变化及 20 秒观察，零新 collect 和统计 Cookie 读写。模拟 TCF/CMP 不等同真实 Google 消息覆盖和合同的正式外部验收。真实采集/广告曝光成功 0，付费翻译/API 0。

真实 native WPCode 备份/应用/恢复演练验证原代码和条件、原广告、三语 policy 和 footer、保留既有 Polylang term 21 并正确连接英文，恢复时英文重新独立且 zh/ja 原 term 保留。额外在本地正式 `history_run_start` 启动 native job、打开两门目标语言自动化的情况下演练，原 plan/cursor/Job/完整 history SHA、Cron 时间及自动任务 SHA 完整一致，自动任务数 0。任何 fixture 数据均为本地测试。实际配置或恢复会产生正常 WordPress 保存记录/修改时间，不直接删除已有 revision 或重写历史业务数据。

回归：P0 113 检查、P6 含 P1 的 161 PASS 行、P7 含 P1/自动发布及调度的 333 PASS 行、P6 Cron 8、P5 Series 5、Field 6、原 History 9、P2/P3 缓存与 SEO 六个脚本、七个结构/字段/模型参数脚本全部通过。P5 人工重排测试最初在已经启用 P7 自动策略的旧 fixture 上触发了预期差异；独立重置干净 fixture 后原 P5 5 项通过，P7 的正常新增排序及低频调整边界仍由原 P7 测试保护。P5 intl 扩展使用此前本地包复跑通过。无正式共享源码修改或新回归失败保留。

## 4. 外部待确认及正式部署停点

Google AdSense 与 Go 共用 publisher、GA4 measurement、百度站点 ID。2026-12-20 Go 实测同账户的广告与分析 Consent Mode 设置已保存、Publisher 1/8 在同意时 true 且拒绝时 false，真实非适用与强制场景已核实。不可据此假定三个博客实际消息覆盖。AdSense Privacy & messaging → European regulations → Manage/Settings：确认现有已发布消息覆盖三博客域、简中/英语/日语、拒绝管理及撤回、政策地址、现有广告伙伴、广告与分析 Consent Mode、自有用途 1/8；保持已正确设置，可能存在其他地区消息独立验证。GA4 Admin → Data streams、Data collection、Data retention、Product links：确认共用属性实际配置、地区 override、Google signals、广告个性化、Ads 关联及 2/14 月及新活动重置；百度统计管理→网站/代码/数据设置：当前实际静态 hm.js `dm` 含根域与 en，需确认 ja 是否通过根域覆盖和真实报表记录，当前数据报告/保留及授权处理。实际外部控制台未获得已认证读权限；无需重复创建账户/属性/消息，任何配置修改均须另授权。Google 欧规消息支持日语、简体中文、英语，根据设备语言及选择配置显示。用户必须确认三语政策正文及仍待核实的控制台值。

官方参考：[Google CMP API](https://developers.google.com/funding-choices/fc-api-docs)、[Basic Consent Mode](https://developers.google.com/tag-platform/security/concepts/consent-mode)、[Google AdSense consent mode](https://support.google.com/adsense/answer/16053245)、[自有用途](https://support.google.com/adsense/answer/10960671?hl=en)、[消息语言、预览与覆盖](https://support.google.com/adsense/answer/10924669?hl=en)、[GA4 数据保留](https://support.google.com/analytics/answer/7667196)、[百度统计隐私政策](https://tongji.baidu.com/web/help/article?id=330&type=0)、[百度暂停数据采集](https://tongji.baidu.com/web/help/article?id=363&type=0)。法律适用性、外部供应商实际处理及生产实时投放不能由模拟技术验收概括。

唯一下一步：维护者审阅确认三语政策、核实或提供上述外部控制台现有状态，并对正式部署检查点明确授权。部署时保护原历史任务当前安全间隙、备份 WPCode、三政策页及翻译关系、三导航原记录，检查本地候选和现场 SHA，使用 native CLI operator 完成；仅刷新受影响的公开 HTML 缓存/CDN，保留 JSON/XML/媒体等无关路径，保证三语真实 CMP 覆盖、实际同意信号与撤回、广告和统计不重复、全部翻译/任务数据完整。严格依据 AGENTS.md 独立生产授权。当前生产配置、数据库、外部账户和 Go 项目均未修改，也未推送远程 Git。

完整原始证据及部署候选 SHA 与最终 checkpoint 在 `tmp/p8-repair-audit/`。最终部署检查点单独记录实际本地 Git commit、绝对候选路径、生产暂存及目标对象、精确菜单候选和备份恢复说明。
