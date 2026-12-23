# AGC Browser vs Nook v1.7.0 功能实测对照清单

基线对照：`Nook v1.7.0` (`d4cc502a`) vs `AGC Browser`（macOS arm64，CEF 158 / Chromium 158）。  
可将两款浏览器并排打开，按模块逐项勾验。

---

## 一、侧栏、空间与主题（Spaces & Chrome）

- [ ] **Space 切换与管理**：底部 Dock 点击切换、触控板在侧栏横向双指滑切、`Cmd+Opt+←/→`、`Ctrl+1..9`、右键新建 / 重命名 / 改图标 / 删除 Space。
- [ ] **Space 渐变主题 & 纹理 & 独立浅/深色**：Space Actions > `Edit Theme Color…` → 1–3 色画布拖拽、色轮、3 页 27 套预设、4 种纹理旋钮点击切换与拖拽强度、**Appearance（System / Light / Dark）单 Space 独立外观**；重启后各 Space 主题独立保留；未设主题的 Space 是系统强调色到窗口底色的渐变，窗口失去焦点时变淡、看不出色带。
- [ ] **侧栏拖拽调宽 & 悬停呼出**：拖拽侧栏右边缘（164–500pt、260pt 自动吸附、拖到 <82pt 自动隐藏、双击复原 260pt）；`Cmd+S` 隐藏侧栏后，鼠标贴窗口左边缘自动滑出 `#hover-sidebar-overlay`，点击 `Pin Sidebar` 恢复。
- [ ] **多 Profile & 隐私窗口**：`Profiles` 菜单新建 / 重命名 / 切换 Profile（站点 Cookie / Storage 互不串数据）；`Cmd+Shift+N` 新建独立隐私窗口（不记录历史 / 归档 / 下载历史 / 域名缩放），整个界面带紫色罩色。

---

## 二、标签、文件夹与组织（Tabs & Folders）

- [ ] **Command Palette & 地址栏编辑**：`Cmd+T` / `Cmd+L` 居中 765pt 命令面板（搜索打开标签、跨 Space 切换、匹配本机历史与站内搜索）；点击侧栏地址栏打开 440pt 锚定浮层。
- [ ] **Favorites & Pinned & 5 层嵌套文件夹**：四列 Favorites 网格、`Cmd+D` 固定 / 取消固定、新建 / 嵌套 / 折叠 / 展开 / 按字母排序 / 删除文件夹；悬停已加载固定项显示 `-`（卸载）与回到初始 URL 箭头、未加载项显示 `×`（移除）。
- [ ] **跨区拖拽与行内重命名**：普通标签 ↔ 文件夹 / Pinned ↔ Favorites 跨区拖拽（带跟手卡片与触控板震动）；右键 `Rename` 行内编辑与 `Reset Tab Name`。
- [ ] **标签进阶操作**：
  - `Ctrl+Tab` / `Ctrl+Shift+Tab` 打开 MRU 最近标签切换浮层（支持重复按切换、回车确认、`Esc` 取消）。
  - 右键普通标签：`Select Tab` 多选后批量固定 / 卸载 / 关闭、`Close Tabs Above`、`Archive Tab`。
  - 侧栏分割线悬停 `↓ Clear` 清空非活跃普通标签；点击 Space 标题折叠 / 展开 Pinned 区。
- [ ] **会话懒恢复 & 休眠**：重启后普通标签零 CEF 进程懒恢复；`Cmd+Shift+T` 恢复关闭标签；`View > Unload Inactive Tabs` 与 Settings 空闲休眠（保护当前页、活动中下载、播放中媒体）。

---

## 三、招牌窗口交互（Split View / Peek / Mini Window / Library）

- [ ] **Split View 双栏分屏**：`Cmd+Shift+D` 或右键 `Open in Split View` → 双栏并排加载、拖拽中间分界线调宽（双击复原 50/50）、窗格顶部切换焦点 / 交换左右（`Swap Split Panes`）/ 关闭单侧；关闭任意分屏标签自动退出分屏。
- [ ] **Peek 预览浮层**：触发 Peek 后居中模态浮层预览，`Esc` / 点击背景关闭，支持一键 `Expand to Tab` 或 `Open in Split`。
- [ ] **External Mini Window**：开启 Settings > `Open external links in Mini Window` 后由外部链接呼出 680×560 独立小窗，点击顶部 `Open in Space` 一键归入目标 Space。
- [ ] **Library & 30 天归档**：`Cmd+Shift+L`、底部 Dock 书库图标，或在第一个 Space 上继续向右滑，整个浏览器（侧栏 + 网页）向右滑开，露出下面的 Library（两段式：前半程侧栏淡出，后半程 Library 完整显现）；左侧 110pt 页签列切换 **History / Archive / Spaces / Downloads**；底部 Dock 的 Downloads 按钮与 `Downloads` 菜单直接打开其中的 Downloads 页；在 Library 上横向滑动、点右侧网页、点 Back 或按 Esc 关闭；按住页签列空白处可拖动窗口；History 可搜索并按 Today / This week / This month / All time 过滤，点击在当前标签打开；Spaces 每个 Space 一列，点击切换；Downloads 悬停出现 Open / Copy / Show in Finder / Move to Trash；关闭普通标签自动进入 Archive，支持多词搜索与一键还原到原 Space；Settings 可调 `Auto-archive tabs after`。

---

## 四、网页体验、地址栏与工具（Web UX & Tools）

- [ ] **原生加载错误页 & 加载指示 & Toast**：访问不存在域名 / 断网 / 无效证书页 → 渲染原生错误页（`Try Again` + 条件 `Go Back`，无效证书严格拒绝无跳过）；加载中页面上方留白里显示居中的小胶囊（150 → 300 → 消失），地址栏不再有进度条；`Cmd+Shift+C` 复制 URL、归档、卸载等弹出右上角 Toast。
- [ ] **Site Settings & 按域名记忆缩放**：悬停地址栏点击 `switch.2` 打开 280pt 站点设置浮层 → 缩放 `-` / `+` / `Reset`（按 Nook 50%–200% 阶梯且按域名持久化，隐私隔离）、权限状态查看与重置、单站广告拦截开关、`Boost…`、`Inspect / DevTools`、`Clear Cookies and Site Data…`。
- [ ] **原生 CEF DevTools**：`Cmd+Opt+I` 或网页右键 `Inspect Element` 打开 Chromium 原生 DevTools。
- [ ] **媒体控制、静音、PiP、打印、截图与 PDF**：
  - `Cmd+Shift+M` 或右键静音 / 取消静音；后台媒体标签在侧栏底部显示媒体条（静音 + `Return to Tab`）。
  - `Cmd+Shift+V` 开启 Picture-in-Picture，切换后台标签后在侧栏停靠播放，点击 `Float PiP` / `Dock to Sidebar` 互切。
  - `Cmd+P` 原生打印、`Cmd+Shift+P` 原生网页 PNG 截图保存。
  - 打开 `.pdf` 链接显示浮动控制条：缩放、Open in Preview、打印、保存，页面底部居中，指针移动时出现、3 秒后淡出（AGC-91）。
- [ ] **页内查找**：`Cmd+F` / `Cmd+G` / `Cmd+Shift+G` / `Esc` 计数与高亮 *(已知限制：Enter 自动滚动受上游 CEF M158 `#4372` 阻塞)*。

---

## 五、隐私拦截、路由、定制与生态（Blocker / Routing / Boosts / Extensions / AI）

- [ ] **广告与追踪拦截器 + 订阅 + 元素隐藏**：
  - 访问广告 / 追踪域（如 `https://doubleclick.net`）触发原生拦截页（`Continue` 临时放行 / `Go Back`）。
  - 带 `utm_source` / `fbclid` 参数或 `l.facebook.com/l.php?u=...` 链接自动净化 / 跳过重定向。
  - AGC-205：`codecs-5` 本地候选的普通档案默认使用完整版 uBlock Origin，首次导航、重启、站点暂停和恢复均验证网络请求与元素隐藏；隐私窗口保留独立原生防护。真实商店批准后安装、更新和卸载仍待验收。
  - Settings > **Ad & Tracker Blocker**：切换 EasyList / EasyPrivacy / uBlock / AdGuard 中文等订阅、点击 `Update Filter Lists` 拉取规则、管理站点白名单。
- [ ] **Air Traffic Control & Site Search & `agc-browser://`**：
  - Settings > **Links & Air Traffic Control**：添加域名路由规则（如 `github.com → Work`），打开子域自动切到目标 Space（不劫持页内 OAuth 登录）；开启 `Allow agc-browser:// launcher links`。
  - Settings > **Site Search**：添加关键词（如 `gh` → `https://github.com/search?q={q}`），在命令面板输入 `gh myphp` 直接跳转站内搜索。
- [ ] **Boosts & Site Tweaks**：Site Settings > `Boost…` 修改当前站点字体 / 字号 / 自定义 CSS、添加 Zap 选择器或点击 **`Pick on Page`** 在页面上悬停高亮点击隐藏元素、支持 **`Copy JSON`** 分享；Settings > **Site Tweaks & Boosts** 开关隐藏 YouTube Shorts / 评论、Reddit 推广帖。
- [ ] **自定义快捷键**：Settings > **Keyboard Shortcuts** 编辑任意 17 项快捷键（验证冲突报错提示、保存后菜单栏立即更新、`Reset All Shortcuts` 还原）。
- [ ] **浏览器扩展（M5.1）**：Settings > **Extensions** 可选择 MV3 目录、`.zip` 或 `.crx`（CRX2/CRX3）并核对权限同意弹窗。验收要用实际页面请求核对安装、禁用、卸载；管理列表和 `#extension-popup-panel` 不能证明后台已加载。当前进程启动参数仅加载共享 MV3，档案专属和隐私窗口授权仍待引擎支持；完整 uBlock Origin 的内置加载另见 M3.10c。
- [ ] **AI 侧栏助手、MCP Client、Look It Up & 本地 DevMCPServer（M5.2 / M5.3）**：
  - Settings > **AI & Developer**：默认均为关闭；开启 AI 助手后按 `Cmd+Shift+A` 打开右侧 SSE 流式对话面板；支持添加外部 **MCP Server**（HTTPS / 回环 HTTP）供 AI 工具调用。
  - 在 Command Palette 输入检索词点击 **`Look It Up`** 弹出多网页汇总卡片 `#lookup-panel`（支持一键 `Peek` / `Open` 来源页）。
  - 开启本地 DevMCPServer（`127.0.0.1:47823`，`0600` Bearer Token）供外部 Agent 鉴权调用。
- [ ] **数据迁移 & 更新胶囊**：`File > Import Browser Data…` 导入 Arc / Safari / Dia 数据；`Help > Check for Updates…` 检查更新。

---

## 六、macOS 顶部菜单栏逐项对照（对齐 Nook `NookCommands.swift`）

- [ ] **File**：`New Tab`、`Reopen Closed Tab`、`Pin / Unpin Tab`、`Copy Current URL`、`New Window`、`New Private Window`、`Import Browser Data…`、`Print…`、`Capture Page Screenshot…`、`Close Tab`、`Close Window`
- [ ] **Edit**：标准 Undo / Redo / Cut / Copy / Paste / Select All
- [ ] **View**：`Toggle Sidebar`、`Collapse All Folders`、`Expand All Folders`、`Organize Tabs…`（`Cmd+Shift+Opt+O`，先展示去重/分组预览弹窗再应用）与 `Undo Last Organize`（一键还原）、`Add Split View` / `Swap Split Panes` / `Exit Split View`、`Open Command Bar`、`Back` / `Forward` / `Reload` / `Reload Ignoring Cache` / `Reload Without Ad Blocker` / `Translate Page / Show Original` / `Stop Loading`、`Mute / Unmute Tab`、`Picture-in-Picture`、`Next / Previous Recent Tab`、`Unload Inactive Tabs`、`History…`、`Library…`、`Downloads`、`Settings…`、`Find in Page…` / `Find Next` / `Find Previous` / `Close Find Bar`、Zoom（Reset / In / Out）、`Toggle Developer Tools`、`Toggle AI Assistant`、Full Screen
- [ ] **Spaces**：`Next Space`、`Previous Space`、Space 1..9（`Ctrl+1..9`）、`New Space…`、`Rename Current Space…`、`Space Icon`、`Delete Current Space…`
- [ ] **Profiles**：Default / 各命名 Profile 切换、新建 / 重命名 / 重置 / 删除 Profile
- [ ] **Privacy**：`Site Permissions…`、`Clear Cookies`（当前站点 Cookie / 当前 Profile 全部 Cookie，免重启；Site Settings > `Cookies…` 支持按名删除单条 Cookie）、`Clear Current Site Data…`、`Clear Browsing History…`、`Clear Tab Archive`、`Clear Download History`、`Clear Favicon Cache`、`Privacy Cleanup…`（支持 **Last Hour / Last 24 Hours / Last 7 Days / All Time** 时间范围 + 勾选式清理，保留 Space/收藏/固定）、`Reset All Browser Profiles and Quit…`
- [ ] **Extensions**：`Install Unpacked Extension…`、`Manage Extensions…`（`Cmd+Shift+E`）、`Chrome Web Store`
- [ ] **Appearance**：`Edit Space Theme…`、`Boost This Site…`
- [ ] **Window / Help**：标准窗口管理、`Welcome to AGC Browser…`、`Make AGC Browser Default Browser`、`Check for Updates…`、`Share Crash Report…`

---

## 七、自动化基准与回归命令

```sh
# 静态分析 + 全量无头回归（541 checks）
php ../myphp/bin/myphp analyze && php ../myphp/bin/myphp test

# 1 / 10 / 50 / 100 标签 UI 帧时与检索性能基准
php tests/bench_m312.php ../myphp

# 跨浏览器包体 / 启动 / 内存对比（前台桌面会话加 --run）
php tests/bench_compare.php --run --samples=10 --url=https://example.com

# 真 CEF 多进程签名生命周期探针（spaces / saved / private / permissions / auth）
php tests/profile_lifecycle_smoke.php ../myphp spaces
```
