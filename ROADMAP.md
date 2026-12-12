# AGC Browser — Roadmap

**Status:** M0 and M1.1–M1.8 passed. First AGC Browser interactive screenshot shows real Google page and native UI; native sidebar and keyboard menu polish built; multi-tab quit, zoom, progressive loading/Stop and foreground launch verified. Broader UI regression and production M1 qualification/M2 gates remain open.

See [功能与问题修复对照表](docs/development-log.md) for the feature/problem/cause/fix/actual verification index.

## Deliverables

- [MyPHP](https://github.com/owner888/myphp): optional `src/Plugins/Chromium/`, FFI/native lifecycle, page/surface hosting, request contexts, integration tests and platform packaging. The [framework roadmap](https://github.com/owner888/myphp/blob/main/docs/browser-roadmap.md) specifies the integration details.
- **AGC Browser** (`owner888/agc-browser`): PHP application, native browser chrome, state and persistence, user workflows, branding and product releases. Use Composer to depend on verified MyPHP versions; side-by-side source checkouts are for development only.

The browser will use Chromium on macOS, Windows and Linux, not a silent WebKit fallback. Reference Arc's workflows and Nook's product architecture without copying their code or names. CEF is not a complete Chrome product; extensions and other browser-specific capabilities require independent verification.

## M0 — Technology gate (MyPHP)

- [x] Approve and pin official CEF `158.0.7` / Chromium `158.0.8127.108` for macOS arm64, checksum and license inventory.
- [x] Verify actual CEF API `15800` and ABI hash via PHP FFI; compile a native helper that initializes the sandbox before loading CEF (launch and sandbox verification pending).
- [x] Build the test-only Cocoa host and ad-hoc signed CEF development bundle.
- [x] Build with the real MyPHP static launcher, verify system-only launcher dependencies, observe GPU/utility children. `scripts/cef-sdk.php smoke` now reaches CEF initialization but blocks on the system AuthenticationServices passkey query in the remote session; no page yet. `smoke-build` provides an interactive test app; `smoke-package` produces a signed-round-trip-verified 156.4 MiB ZIP for transfer. See framework roadmap M0.3 for evidence and next gate.
- [x] Interactive Mac reports CEF initialization and browser creation with the earlier smoke host. Process exited before title/load; corrected extra ref releases and assigned a separate test-only OSCrypt keychain identity in MyPHP.
- [x] Corrected static bundle at `7063e0bc` passed the first interactive page title/load and shutdown smoke. See MyPHP M0.5.
- [x] Observed all three browser create/load/close callbacks at `fa1869ff`.
- [x] Final CEF shutdown after three cycles passed at `1207f8e1` after prompt denial; own handlers zero, shutdown ~78 ms. Preserve earlier watchdog failure. See MyPHP M0.6/M0.7.
- [ ] Production credential/encryption lifecycle (test denial logged encryption unavailable; no real credentials were used).
- [x] `smoke-ui` screenshot shows real native sidebar and CEF page with committed Chinese/English input; manual shutdown passed.
- [x] `smoke-composition` screenshot shows native sheet and typed native input over actual CEF under Metal.
- [x] Corrected frame-synchronized native resize and sheet interaction reported normal at `931e80a2`.
- [x] External native message pump interactive smoke at `cd9fd630` passed, 28.78 s loaded with 0 PHP polls and clean shutdown; native resize matched.
- [x] `smoke-idle` at `8f378b9f`: 15 s, zero PHP polls, ~2.03% one-core main CPU; sampled RSS sum mean 647.4 MiB; renderer sandbox initializer and seven observed helper cleanup pass. See M0.12 (not full sandbox audit).
- [x] Developer confirmed live CSS viewport during drag and `smoke-navigation` at `37e88a23` passed local A/B, back/forward/reload and shutdown.
- [ ] A real Chromium page alongside MyPHP's native GPU sidebar, navigation and title/load events.
- [ ] Safe UI-thread handoff, renderer/GPU/helper processes, reference ownership, shutdown, sandboxing.
- [ ] Resize/Retina, IME, native overlays and context menus; signed packaged test host, verified on a clean system. Normal MyPHP apps remain unchanged.
- [ ] Measure idle CPU, memory and navigation; select actual surface/API based on results.

Gate: measured native feasibility passed on interactive macOS arm64; sandbox initializer/observed cleanup passed, no WebKit stand-in. Full production permissions, persistent credentials, accessibility/menus/clipboard and clean release-machine deployment are M1 qualification, not completed.

## M1 — Optional Chromium integration (MyPHP, in progress)

- [x] M1.1 `smoke-multi` passed at `d7222b2e`: distinct pages/independent history, surviving page navigates after closing sibling, zero handles and handler objects.
- [x] M1.2 typed PHP wrappers: `a08f3d43` multi/navigation regression passed.
- [x] M1.3 native ordered events per page: `e9d08ec6` multi/navigation event smoke passed.
- [x] M1.4 `12719f1c` event-driven listener delivery and multi-page clean shutdown passed.
- [x] Navigation diagnostic at `646e226e` passed after prompt denial, historical exit 2 retained.
- [x] M1.5 `524d0130` fixture-keychain navigation passed without prompt; production credentials remain normal OS-backed.
- [x] M1.6 `647d4c55` public WebView local preview `smoke-api` passed events, independent pages and shutdown.
- [x] M1.7 `33c58b2c` real HTTPS, forbidden URL rejection, history and shutdown passed.
- [x] M1.8 `5b32a5a5` normal CLI `examples/chromium-preview --smoke` packaged HTTPS/bootstrap/automatic shutdown passed on interactive MacBook; no keychain prompt observed, not persistent credential validation.
- [x] M1.9 initial product app interactive screenshot/log shows real Google page and native toolbar/sidebar; startup passed, app still running (no shutdown result). No credentials/persistence/search/downloads or release claim.
- [ ] M1.10 native tagged sidebar selection pill, toggle, native menu shortcuts (Cmd+T/W/L/R) and explicit FocusState handoff from CEF; 21 headless checks and build pass, interactive tabs/keyboard/close regression pending.
- Duplicate launch result: existing CEF Profile caused normal singleton forwarding but PHP fatal. MyPHP now treats CEF process-notified as normal exit, reactivates existing window and guards running bundle before rebuild. Compiled/headless pass, actual repeated launch retest pending. Quit with Cmd+Q before rebuilding; do not remove the cache. Remaining M1 qualification continues.
- [x] M1.11 actual AGC multi-tab quit retest passed (`handles 0, live handlers 0/0`) after async native close correction; earlier failure retained.
- [ ] M1.12 Page loading/history event, Stop/Reload, force refresh, zoom/actual size menu and current factor display; headless/build pass, `smoke-api` controls and actual UI regression pending. Developer observed intermittent zoom, 75% screenshot, and page disappearance on Stop; clean multi-tab exit repeated. Use native zoom roles (Cmd+= too) and native step commands, log actual factors; bind Stop/Reload to the displayed action/tab rather than re-querying and possibly reloading, preserve committed URL on canceled loads. `smoke-stop` added; actual UI/slow cancellation retest pending.
- [ ] M1.12 follow-up: real logs demonstrate rapid native zoom advances/reversals and Stop with unchanged URL, clean shutdown. Reported delayed all-at-once page appearance. First navigation now requests native surface immediately via `showWeb` rather than waiting for committed URL; log surface and navigation timing without URLs. Add `smoke-progressive` and a two-color streamed fixture; compare actual Chrome/AGC rendering. Headless/build pass, visible progressive paint and Stop retention pending.
- [x] MyPHP macOS `smoke-progressive` actual GUI smoke passed: surface shown before navigation, partial animation frames before load completion, full response check about five seconds later; clean zero handles/handlers. This is a rendering-opportunity check, not a pixel comparison.
- [x] Actual AGC green/blue fixture and Stop retention confirmed by developer; native surface shown ~27 ms from request, before commit, stop retains URL, full reload takes the fixture's five seconds.
- [ ] Standalone `smoke-stop`, other loading/focus regression and production security/profile qualification still pending.
- [ ] M1.13 cold launch foreground: developer reports Dock click needed. Start the window hidden, `readyToShow` posts show on normal run-loop turn after first frame; use modern macOS activation API and log app active/window key. Build/headless pass, retest failed (`active=no, key=no`). MyPHP now launches the exact .app through LaunchServices rather than directly executing its binary, forwards stdout/stderr, graceful Ctrl+C/Cmd+Q. Actual developer foreground/log/normal quit retest passed: app/window active/key after keychain dismissal, terminal returned with zero handles/live handlers. Retain earlier failure; subsequent foreground again failed despite LaunchServices (active at start, inactive at first frame with keychain denial). First logical New Tab now has no native page; normal window shows, CEF created only at first URL in same tab; 64 checks/build pass. Developer confirms lazy New Tab foreground retest works; repeated cold launches and blank/real close evidence pending. Ctrl+C-specific and production keychain/security qualification pending.
- [ ] M1.14 omnibox URL or Google search, pending/current address per tab, CEF `addressChanged` for SPA/fragment, preserve focused edits, reject unsupported/credential URLs. Fixed Unicode host classification under PHP C locale. 53 headless checks, build/signature and local redirect/SPA fixture HTTP checks pass; actual GitHub direct, English/Chinese Google and final HTTPS address screenshot confirmed; local redirect/SPA and `smoke-api` fragment history pending.
- [ ] M1.15 user-gesture main-frame HTTP(S) target-blank/modifier links as independent app-owned foreground/background tabs. Native popup is canceled, no auto/iframe/unsupported URL, opener or form replay. Background keeps selection/draft; ignore requests from closed/hidden source. 58 headless checks, native compile and app signature pass; developer confirms `_blank` opens; background/denial/history and shutdown pending. Title UX correction: known destination URL from request before native creation, real title replaces it, ignore late blank events and update provisional redirect URL; 73 checks/build pass, developer confirms title transition. New report disabled Back/Forward hover face; fix shared MyPHP Button disabled icon-only/press/action checks, 417 framework headless checks and bench pass; actual hover retest pending.
- [ ] M1.16 native find in page: Cmd+F, Cmd+G/Shift+G, Escape, Enter, case, count/ordinal, per-window query with tab re-search/old highlight clear. CEF asynchronous final result tokens, cancel/restart and stale query/tab guards; reference Nook lifecycle but no JS. 82 product/747 framework checks, compile/signature pass; actual screenshot highlights/ordinal advance work, but Enter does not scroll: upstream CEF M158 [#4372](https://github.com/chromiumembedded/cef/issues/4372) open/M160. Keep native API, independent `smoke-find-scroll` gate must pass on fixed SDK; no downgrade/JS emulation. Other smoke/keyboard/tab checks pending.
- [ ] M1.17 native CEF/AppKit context menu: page history/reload/stop/copy URL, link/image background new tab/copy URL, selection Copy, editable native commands with real edit flags. Tab listener opt-in; no unsupported default actions or PHP menu bridge. Nook lifecycle reference; 556 framework/82 product checks/build/fixture HTTP pass; developer confirms actual menu interactions normal; detailed cleanup pending.
- [ ] M1.18 first native downloads: explicit HTTP(S) GET user action/Save Link As, system Save As, coalesced bytes/status, pause/resume/cancel, quarantine verification and session Downloads list (on the Library's Downloads page since AGC-78). Active source close/quit blocked until terminal; no auto-open, background-after-close/history/media save and production safety pending. 803 framework/95 product checks, CEF compile/signed build/slow text fixture pass; developer reports successful download with actual 7/8 MiB progress screenshot; terminal file/pause/cancel/quarantine/cleanup separate.
  - Parallel downloading (development log AGC-86): Chromium's own `ParallelDownloading` feature is turned on at start (needs MyPHP CEF-36), three connections by default for a ranged GET of about 1.3 MB or more. Not measured in a real window yet. A downloader of the browser's own, with more segments, is not planned unless this proves too little.
- [ ] M1.19 favicon: native cookie-free bounded CEF PNG, generation-safe fetch/decode, session origin LRU 200 and globe fallback, bitmap Label preserves native sidebar. 703 framework/105 product checks, benchmark/compile/signature/PNG fixture pass; first actual navigation crashed. Native queued favicon block const shared_ptr reference defect reproduced SIGSEGV standalone, fixed by value; actual host ownership probe/704 framework/105 product/build pass; developer macOS retest confirms no crash, real icons, switching, multi-tab open/close and quit; `smoke-favicon` passed two distinct PNGs, GUI and handlers 0/0. Globe fallback not separately retested; keychain canceled, encryption unverified.
- [x] New Tab keyboard follow-up: developer Cmd+T/Cmd+V required clicking field. Tab-keyed address and explicit AppKit responder handoff; 588/109 checks and signed build pass; developer confirmed macOS GUI retest passed (`7ecfca3f` / `67005e2`).
- [ ] Framework reliability side task: opt-in MyPHP CrashReporter, debug preview local sanitized PHP/next-launch macOS capture before CEF; server private endpoint ready in code, upload disabled until explicit consent/runtime token. 397 framework/105 product, server SQLite 4/39, signed metadata pass; actual native report/HTTPS upload pending. Explicit share via Help > Share Crash Report consent, public existing endpoint, link-only private-safe sanitized copy, latest retained after private ACK. 406/105 checks, server 4/52, signature; deployed HTTPS and native dialog pending.
- [ ] Explicit engine selection, page events and lifecycle, navigation/reload/zoom/find, context menus and DevTools; next profile/site data management.
- [x] M1.20.1 default persistent profile: UserData/Chromium, native cache_path and session cookies. `smoke-profile` on Mac mini seed 111/restore 001/empty 000, encryption unavailable; LocalStorage and empty-root control pass, cookie restore fails. 466/109 checks, signed build. Developer MacBook Air real-keychain retest `9d07d25c` passed 111/111/000, all handlers 0/0; production at-rest encryption, stable signing and persistent authorization pending; do not enter real credentials.
- [x] M1.20.2 current site data clear: fixed native origin operation, Privacy > Clear Current Site Data… confirmation. Actual two-origin smoke target 000000, untouched 111111 (cookies, localStorage, IndexedDB, CacheStorage, SW), stale/duplicate rejection and handlers 0/0. 485/109 signed build; developer GUI confirmed cancel 111111 and clear 000000 (`017fa820`/`288240c`); encrypted restart qualification pending. Profile-wide full clear separate.
- [x] M1.20.3 complete default profile reset: Privacy > Reset Browser Profile and Quit…, cancel pending, clean shutdown then exclusive lock/retire/remove, result on next launch; debug isolated token fixture. Actual smoke-profile-reset 111111→000000, root removed/sibling preserved, handlers 0/0, 498/109 checks/build. Developer screenshots verify next-launch success and Site 000000 (`9c72c38f`/`5bcba92`); cancellation UI and repeated singleton separately pending.
- [x] M1.20.4a named persistent contexts: stable Data ID/name, Profiles menu create/switch/rename, immutable tab/source and favicon scope, native async verified RequestContext/no fallback. Actual same-site default/A/B and second A, A-only clear/all-context reset pass 0/0; restart non-cookie data pass, cookie restore fails background encryption unavailable. 870/122 checks/build; developer Default/Work creation/switch/Cmd+T/real-keychain restart passed (`6ed92718`/`5f2bcfb`); rename UI/three-context desktop restart separately pending.
- [x] M1.20.4b targeted named reset/delete automated lifecycle: normal shutdown, direct child only, pending/success result and disk recheck, Data save then ack. `smoke-profiles-named-reset` and actual packaged `tests/profile_lifecycle_smoke.php` three-process isolation passed (non-cookie synthetic), Work reset empty/name kept, delete disk+name, Default/Personal kept, 0/0. 689/126 signed build; visual dialog/cancel and encrypted cookie deletion separately pending. Private ephemeral contexts follow.
- [x] M1.20.5 private ephemeral windows automated lifecycle: File > New Private Window (Cmd+Shift+N), independent memory-only contexts and tabs/menu ownership, clear state after native close, no catalog/profile directory. `smoke-private` and packaged lifecycle private mode passed real same-site private isolation/shared tabs/close/reopen/restart, regular data kept, 0/0; 720/130 checks/build. Physical shortcuts/visual/link/download and production privacy separately pending.
- [x] M1.20.6a website permission prompt/settings: explicit camera/mic/location/notification allowlist, secure origin/frame guard, real macOS media TCC, native context choices, Privacy > Site Permissions… exact reset. `smoke-permissions-restart` and packaged permissions lifecycle passed actual notification allow/deny/dismiss, geo denial, isolated persisted states, stale/close/sibling reset, hidden tab; 799/131 checks/build. Developer confirmed real camera and microphone granted/tracks stopped (`f545d546`/`9ac75a6`); exact physical UI/TCC sequence, location supply and notification delivery remain separate checks.
  - Local network (development log AGC-82): the bundle declares `NSLocalNetworkUsageDescription` for the system's Local Network privacy (macOS 15 and later), and Chromium's Local Network Access permissions (`local-network`, `loopback-network`) are prompted and listed with the other site permissions (needs MyPHP CEF-35). The system alert appears in a real window, with the system's general text instead of the declared description (not the main-executable UUID shared by every MyPHP app, which MyPHP MAC-01 changed without effect; now suspected: an installed copy of the app under the same identifier, built before the description was declared); denied, a local address fails with error -109 and no hint; the site prompt appears in a real window on a page with frames, and allowed, the page's request reaches a service of this device (development log AGC-95, needs MyPHP CEF-41).
- [x] M1.21a HTTP Basic/Digest and strict certificates automated gate: IO challenge slot, exact origin+epoch, system login, no app saved credentials, no exceptions/client-cert selection. Initial uncontrolled Chrome prompt close SIGSEGV resolved by documented routing switch; auth real loopback and packaged product, invalid TLS -202 and valid HTTPS pass 0/0. Physical secure login/client cert and enterprise schemes separate.
- [x] M1.21b explicit file upload automated gate: opt-in secure main-only regular file chooser, single/multiple native multipart bytes verified, cancel/invalid/folder/stale/close and production no test click symbol. 804/131 signed build; physical system picker and folder mode separate.
- [ ] Full site permission management list, actual location/notification delivery, popup and download completion/control.
- [ ] Multi-page placement, hidden views, renderer failure handling, packaged demo and defensive bridge-isolation tests.

Gate: verified reusable MyPHP API, existing system WebViews unchanged, Chromium package works without a development SDK. Lock the product dependency to a verified MyPHP build.

## M2 — macOS alpha (AGC Browser)

- [x] Initial app entry, `myphp.json`, native views and model/headless tests created as M1 integration prototype; M2 feature/release gate remains open.
- [x] M2.1 spaces and Nook/Arc sidebar shell automated gate: Data ID/profile/icon/selected, separate tab sets, shared contexts intentional, remove space keeps profile; sidebar navigation/address/heading and centered icon dock, hidden detail toolbar. Actual packaged spaces seed/restore twice and named/private/permissions/auth regressions 0/0, 762/144 checks/bench/build; developer supplied actual screenshot comparison: nav overflow/compact URL/dock corrections implemented, 723/148/bench/Spaces/private signed regressions pass; developer revised screenshot confirms all three navigation controls and dock selection; empty-space difference addressed in M2.2a, full 1:1 visual gate remains pending.
- [x] M2.2a Favorites/pinned saved destinations plus empty-space semantics: developer revised screenshot confirms navigation row; remove phantom tab/initial edit/center placeholder; New Tab draft until URL, actual persisted per-space original URL/icon, lazy reopen, Cmd+D/ctx move/unpin. Reference adaptive tile grid and native scroll pinned/New Tab. Actual signed saved two-process and all product regressions 0/0, 766/157 checks/build/bench; revised physical screenshot pending.
- [x] M2.2b anchored local address search panel: real overlay, tab suggestions/Space switching, keyboard/click/dismiss, four-column favorites layout, IME priority. 172 product checks, signed saved CEF regression, actual native synthetic layout capture. Developer foreground visual acceptance pending.
- [x] M2.2b typography refinement: explicit native symbol size/weight/aspect, exact editable medium/semibold, measured 2× reference header/row geometry and working info button. 567/174, native synthetic screenshot, signed CEF; reference clarified as Arc by developer; superseded by the Nook source baseline below.
- [x] M2.2b current Nook v1.7 source baseline: separate global Command Palette (765pt/17pt semibold) and sidebar URL editor (440pt/12pt medium), select-all on fresh focus, 260pt sidebar, adaptive favorites and 36pt New Tab. 442/180, native two-panel captures and signed CEF menu regression; foreground visual gate pending.
- [x] M2.2c1 real Space gradient theme and resizable sidebar: color canvas/1–3 colors/wheel/swatches/intensity/reset; width 164–500/snap260/hide82/double reset, per-Space theme/regular width persisted, private isolated. 785/203, signed Spaces/saved two-process, native 2× fixture image, bench.
  - A Space without a theme follows Nook's `containerGradient` (development log AGC-79): from the system accent mixed into the window colour at the top, paler in a window that is not key, down to the window colour; a private window takes gray and a violet tint over its chrome. The bands seen in the background were not its colours: MyPHP drew gradients into the 8-bit window without dithering (MyPHP development log UI-06). 714 headless checks (0 failed); in the real macOS window on a MyPHP that dithers the developer no longer sees them (2026-12-12); the private window's tint is pending.
  - The window's background goes over to its new colours in 0.22 s as the window shows another Space, gains or loses key status, or theme editing starts or ends, as Nook's `WindowBackground()` (development log AGC-81; needs MyPHP's gradient colour animation, MyPHP development log UI-07). Headless test only; the real-window look is not checked yet.
- [x] M2.2c2 Nook-style three preset pages/gray tone and real texture dial: 27 swatches, four independently generated cached textures, click to cycle and rotary drag, diagonal gradient and persisted noise. 812/218, signed Spaces restart, 2× native capture/bench.
- [x] M2.2c3 per-Space Light/Dark/System appearance scope (`BrowserTheme::$appearance`, `BrowserSpaceRecord::$themeAppearance`, Theme Editor segmented picker); foreground 1:1 visual check remains interactive.
- [x] M2.2d tab hover close and loaded/saved states: 36pt rows/20pt trailing controls, ordinary X, loaded saved minus (unload), unloaded X (remove), actual reset to home on row/favorite, stable identity and clipped weighted title. 813/230, signed saved/Spaces two-process, native corrected image/bench.
- [x] M2.3 persistent nested folders and drag reordering: additive folder tree (max depth 5, cycle guard, collapse/expand, alphabetize, subtree delete closing live CEF tabs), 20pt indent, theme-tinted icons, pointer drag reorder for favorites/pinned/ordinary tabs and drop-into-folder. 845/248, signed saved/Spaces two-process 0/0, native 2× capture/bench.
- [x] M2.4 lazy tab session persistence, Reopen Closed Tab (Cmd+Shift+T) and Space/chrome shortcuts (Cmd+Opt+←/→, Ctrl+1..9, Cmd+S, Cmd+Shift+C): zero upfront CEF renderers on restore, private isolated. 267 checks, signed spaces/saved/private two-process 0/0.
- [x] M2.5 per-profile local browsing history, searchable History sheet (Cmd+Y), Clear Browsing History and Command Palette history matching (private isolated, profile reset/delete clears history). 276 checks, signed spaces/named CEF 0/0.
- [x] M2.6 Settings sheet (Cmd+,), configurable search engine (Google/DuckDuckGo/Bing/Kagi/Baidu), startup session-restore toggle, and bounded persistent download history (private isolated). 286 checks, signed spaces CEF 0/0.
- [x] M2.7 macOS UI polish: inline tab/folder rename (`Rename`/`Reset Tab Name`), cross-section drag (Ordinary↔Pinned/Folder, Pinned↔Favorites), and axis-locked horizontal trackpad Space swipe (`View::onScrollWheel`). 320 framework + 305 product checks, bench, signed spaces/saved CEF 0/0.
- [x] M2.8 first-launch 4-stage Onboarding & real Arc/Safari/Dia data migration (`BrowserImporter`, safe URL filtering, `File > Import Browser Data…`). 316 checks, 35 files analyzed, native 2× GPU capture.
- [ ] Tab and space session restoration, history, downloads, settings, search engine using MyPHP Data.
- [ ] Stable tab/workspace IDs, reliable persistence, secure external-page policy and explicit permissions; restore only session state supported by the engine.
- [ ] Signed macOS package, real GUI interaction and browser integration checks.

Gate: usable basic browser that restores its workspace after restart and isolates external content from native application privileges.

## M3 — macOS beta (Nook v1.7.0 full feature parity & release qualification)

Baseline reference: local Nook `v1.7.0` (`d4cc502a`). Every feature below inspects Nook's lifecycle and interaction first, then implements independently on MyPHP + Chromium/CEF without copying GPL code or WebKit workarounds. Framework-side CEF/AppKit capabilities are coordinated in [MyPHP](https://github.com/owner888/myphp/blob/main/docs/browser-roadmap.md).

### Completed M3 items

- [x] M3.1 background tab hibernation & manual unloading (`Unload Tab`, `View > Unload Inactive Tabs`, configurable `idleUnloadMinutes` in Settings, active-tab & active-download protection). 290 checks, signed spaces CEF 0/0 releasing live views and lazily reloading.
- [x] M3.2 macOS Chromium locale pruning (`chromiumLocales`): `AGC Browser.app` reduced from 367.4 MB to 319.4 MB (-48.0 MB), strict deep codesign & signed spaces CEF 0/0 passed.
- [x] M3.3 native Ed25519 + bsdiff updater plugin & conditional Arc-style UpdateCapsule (`Help > Check for Updates…`, Settings button, private hidden, dev builds never poll). 293 checks, 319.5 MB deep-signed build.

### Phase A — Core Browser UX & Chrome Polish

- [x] M3.4 core chrome & tab power features (PHP; ref: Nook v1.7.0 `LoadErrorView`, `PageLoadingProgressBar`, `ToastView`, `HoverSidebarManager`, `TabSwitcher`):
  - Native load error page (`BrowserTabs::classifyLoadError` for offline/DNS/timeout/strict TLS `-200..-219`/generic, `Try Again` + conditional `Go Back`, no Return hijack, no cert bypass).
  - Page-loading indicator: a capsule in the inset above the page, ref. Nook `WebsiteLoadingIndicator` (`BrowserPageLoadingIndicator`; it replaced the progress bar on the URL bar, removed at the developer's request, AGC-80), and lightweight global Toast notifications (`showToast`/`dismissToast` wired to Copy URL, Clear Tabs, Unload, Pin/Unpin, Close Tabs Above, batch actions).
  - Hover sidebar overlay (`#hover-sidebar-trigger` & `#hover-sidebar-overlay`) when sidebar is hidden, with Pin Sidebar action.
  - `Control+Tab` / `Control+Shift+Tab` MRU recent-tab switcher overlay, multi-tab selection with batch Pin/Unload/Close, `Close Tabs Above` (with `Cmd+Shift+T` restore), `Cmd+.` Stop Loading; verified Collapse/Expand All Folders, Clear Inactive Tabs, and Space-title Pinned fold already wired.
  - Verified: 398 headless checks (0 failed), 35 PHP files analyzed, signed `spaces` CEF two-process lifecycle 0/0 (319.4 MB). Physical GUI/keyboard verification and M2.2c3 (per-Space appearance mode/haptics/1:1 visual gate) remain separate.
- [x] M3.5 Site Settings, per-domain zoom & DevTools (MyPHP CEF + PHP; ref: Nook v1.7.0 `SiteSettingsButton`, `ZoomManager`):
  - Address bar Site Settings popover (`switch.2`, `#site-settings-panel`): host + TLS lock state, live zoom controls (`-`/`+`/`Reset`), per-site permissions readout & reset, `Inspect / DevTools` toggle, and `Clear Cookies and Site Data…`.
  - Per-domain persisted zoom (`BrowserPreferences::$siteZoomJson`, Nook 50%–200% zoom ladder with 90% first step down, only non-100% entries persisted, private windows isolated in memory, restored automatically on page commit).
  - Native CEF DevTools in MyPHP (`host-macos.mm`: `myphp_cef_open_devtools`/`close_devtools`/`is_devtools_opened` + webpage context menu `Inspect Element`; `View > Toggle Developer Tools`, `Cmd+Opt+I`).
  - Verified: 413 headless checks (0 failed), 35 PHP files analyzed, `host-macos.mm` compiled & signed `spaces` CEF two-process lifecycle 0/0 (319.4 MB). Find-in-Page automatic scroll remains blocked on upstream CEF `#4372` (M160); physical DevTools window GUI check pending.
- [x] M3.6 Tab Archive, Library panel & Download UX (PHP + MyPHP Data; ref: Nook v1.7.0 `SidebarMenuArchiveTab`, `LibraryOverlay`, `SidebarMenu`, `DownloadIndicator`):
  - Persistent per-profile 30-day Tab Archive (`BrowserArchiveRecord`/`BrowserArchive`): automatic recording on ordinary tab close, explicit `Archive Tab`, configurable `autoArchiveHours` (`Never`/`12h`/`24h`/`3d`/`7d`/`30d` in Settings) with active-tab & download protection, multi-word search, one-click restore to original Space, profile reset clearing, private-window exclusion.
  - Unified Library panel (`#library-overlay`, `Cmd+Shift+L` & bottom-dock Library button) with 104pt left rail switching Archive, History, Spaces and Downloads, plus live accent download indicator on the bottom dock.
  - Verified: 429 headless checks (0 failed), 37 PHP files analyzed, signed `spaces` CEF two-process lifecycle 0/0 (319.4 MB). Trackpad swipe-past-first-space trigger & Tidy Downloads hover preview remain separate polish items.
  - Library re-ported file by file from Nook v1.7.0 (`LibraryOverlay`, `LibrarySwipeDecision`, `SidebarMenu*`, `PlatformPageView` leading pull; development log AGC-77): it lies under the browser, which slides aside as a whole; a trackpad swipe past the first Space draws it out and a sideways swipe pushes it shut; its History, Archive, Spaces and Downloads pages follow Nook's layout. Confirmed by the developer in the real macOS window with a trackpad (2026-12-12). The sidebar's Downloads button, the Downloads menu item and a close held back by unfinished downloads open its Downloads page, which replaces the Downloads sheet (AGC-78). Tidy Downloads hover preview remains a separate polish item.
  - Downloads page (development log AGC-84): rows say what the file is and the host it came from, and are ordered and grouped by when the download started; the history keeps the source address, without query or credentials, and the start time. Seen in a real window: a download's row reads "PDF from" and its host, under Today, then Yesterday. The profile filter, dragging a row out as its file, Quick Look thumbnails and an Open button that names the application are done (AGC-92, needs MyPHP SHELL-01); headless tests only, the macOS calls behind the thumbnails and the application's name have not run yet. While the Library shows, the sidebar under it is hidden from assistive technology (AGC-93, needs MyPHP UI-12).
  - Download preview (development log AGC-85): a click on a finished download opens it in place, a Quick Look card over the window with close, previous, next and Open, as Nook's `DownloadPreviewOverlay` (needs MyPHP's Quick Look view, MyPHP development log UI-08). Checked by the developer in a real window: the card opens, shows a PDF and scrolls it. Other kinds of file, and the card's fade and rise frame by frame, are not checked.

### Phase B — Signature Windowing, Media & Page Tools

- [x] M3.7 Split View, Peek & External Mini Window (PHP + MyPHP multi-WebView; ref: Nook v1.7.0 `SplitViewManager`, `SplitTabRow`, `PeekManager`, `ExternalMiniWindowManager`):
  - Split View (`enterSplit`/`openNewTabInSplit`/`swapSplitPanes`/`exitSplit`/`resizeSplit`): dual side-by-side CEF panes with draggable 0.2..0.8 divider (double-click resets 50/50), per-pane focus header, Swap/Close Pane controls, `View` menu (`Cmd+Shift+D`), tab context menu, and automatic cleanup on pane close.
  - Peek (`openPeek`/`dismissPeek`/`expandPeekToTab`/`expandPeekToSplit`): centered modal preview overlay (`#peek-overlay`) with safe http(s) filtering, same-URL toggle, live profile-scoped CEF view, `Esc`/backdrop dismiss, Expand to Tab, and Open in Split.
  - External Mini Window (`BrowserApplication::openMiniWindow`, `miniMode`, `adoptMiniIntoSpace`): compact 680×560 standalone window with `Open in Space` toolbar action adopting into target Space.
  - Verified: 445 headless checks (0 failed), 37 PHP files analyzed, signed `spaces` CEF two-process lifecycle 0/0 (319.4 MB). Shift-hover Link Preview card & physical multi-pane CEF resize drag check remain separate.
- [x] M3.8 Media Controls, Audio Mute, Native Print & PDF Controls (MyPHP CEF + PHP; ref: Nook v1.7.0 `MediaControlsView`, `PDFControlsView`):
  - A PDF itself did not show in a real window (development log AGC-87): the engine host canceled Chromium's PDF viewer frame. Fixed in MyPHP (CEF-37) and seen working. The PDF controls gain Save PDF, as Nook's have (AGC-88, needs MyPHP `Page::downloadURL`); it downloads in a real window. Chromium's own viewer toolbar is hidden, as Nook hides WebKit's (AGC-89, MyPHP CEF-39); seen in a real window, the address without the parameter. The controls are now a port of Nook's `PDFControlsView` (AGC-91, `BrowserPdfControls`, needs MyPHP `onContinuousHover`, MyPHP development log UI-09): five buttons with Open in Preview, centred over the bottom of the page, shown as the PDF loads and while the pointer moves over the page, gone three seconds later. Headless tests only; not seen in a real window yet. Not planned: page navigation and fit-to-width, which Nook's controls do not have either.
  - MyPHP native CEF (`host-macos.mm`/`Runtime`/`PageHandle`/`LocalPage`): `myphp_cef_set_audio_muted`, `myphp_cef_is_audio_muted`, and `myphp_cef_print` wired into `Page::setAudioMuted()`, `Page::isAudioMuted()`, and `Page::print()`.
  - Product sidebar Media Controls bar (`#media-controls-bar`) for audible/muted background tabs with Mute/Unmute and "Return to Tab", active-media protection in tab hibernation & auto-archive, `File > Print…` (`Cmd+P`), `View > Mute / Unmute Tab` (`Cmd+Shift+M`), tab context menu Mute/Unmute, and floating `#pdf-controls-bar` on `.pdf` pages.
  - Verified: 455 headless checks (0 failed), 37 PHP files analyzed, compiled `host-macos.mm` & signed `spaces` CEF two-process lifecycle 0/0 (319.4 MB). Floating PiP video dock, full-page portrait capture, and page translation offer remain separate follow-ups.

### Phase C — Routing, Customization, Content Blocking & Site Tweaks

- [x] M3.9 Air Traffic Control, Custom Site Search & Launcher URL Scheme (PHP + MyPHP Data; ref: Nook v1.7.0 `SiteRoutingManager`, `SiteSearchEditor`, `LinksSettingsView`, `nook://`):
  - Air Traffic Control (`BrowserRouting::matchSpace`, `BrowserPreferences::$routingRulesJson`): exact & subdomain matching (longest-match wins), OAuth/SSO sign-in exclusion, private-window exclusion, enable/disable/delete in Settings > Links & Air Traffic Control.
  - Custom Site Search (`BrowserRouting::resolveSiteSearch`, `BrowserPreferences::$siteSearchesJson`): keyword prefix expansion (`<key> <query>`) inside `NavigationInput::resolve()`, strict http(s) template validation, persisted in Settings > Site Search.
  - Opt-in Launcher URL Scheme (`BrowserRouting::parseLauncherUrl`, `BrowserApplication::handleLauncherUrl`, disabled by default): supports `agc-browser://open?url=...&space=...&reuse=1`, `search?q=...&space=...`, `space?name=...`, ATC priority, and optional external Mini Window setting.
  - Verified: 475 headless checks (0 failed), 38 PHP files analyzed, signed `spaces` CEF two-process lifecycle 0/0 (319.4 MB). Customizable keyboard shortcut rebinding UI & macOS `Info.plist` URL scheme OS registration remain separate.
- [x] M3.10 Built-in Ad & Tracker Blocker (MyPHP CEF IO-thread hook + PHP; ref: Nook v1.7.0 `NookBlocker`, `BlockedPageView`, `TrackingParamStripper`, `URLSkipper`):
  - MyPHP native CEF (`host-macos.mm`/`Runtime`): thread-safe IO-thread domain suffix blocker (`myphp_cef_set_content_blocker` / `Runtime::configureContentBlocker`) blocking subresource ad/tracker requests while respecting per-site allowlist.
  - Product (`BrowserContentBlocker`): curated ad/tracker blocklist enabled by default, per-site allowlist (persisted & toggled directly in URL bar Site Settings and Settings > Ad & Tracker Blocker), native `#blocked-page-view` ("Continue to host" session bypass + "Go Back"/"Close"), tracking parameter stripper (`utm_*`/`fbclid`/`gclid`…), and redirect wrapper skipper (`l.facebook.com`/`google.com/url`/`out.reddit.com`).
  - M3.10b Filter List Subscriptions & Cosmetic Element Hiding (`BrowserFilterLists`): EasyList / EasyPrivacy / Peter Lowe's / uBlock Filters / AdGuard Annoyances / EasyList Cookie / AdGuard Chinese catalog, ABP `||domain^`/`@@||` + hosts parser, `##`/`domain##`/`#@#`/`~domain` cosmetic CSS compiler injected via `Page::applyStyle('adblock-cosmetic', $css)`, ETag-cached HTTPS refresh (`Update Filter Lists`), and Settings toggles.
  - Verified: 528 headless checks (0 failed), 46 PHP files analyzed, compiled `host-macos.mm` & signed `spaces` CEF two-process lifecycle 0/0 (319.5 MB).
- [x] M3.11 Boosts & Site Tweaks (MyPHP CEF isolated CSS injection + PHP; ref: Nook v1.7.0 `BoostTweaks`, `BoostPanel`, `NookTweaks`):
  - MyPHP native CEF (`host-macos.mm`/`Runtime`/`PageHandle`/`LocalPage`/`Page`): `myphp_cef_apply_style` / `Page::applyStyle()` upserting/removing a single `<style id="agc-style-...">` element in the page's sandboxed world with strict escaping and zero native bridge.
  - Product (`BrowserBoosts`, `BrowserPreferences::$boostsJson`/`$siteTweaksJson`): per-site Boosts (font family, 75%–150% scale, custom CSS, enable/delete) edited from Site Settings > `Boost…` (`#boost-editor-panel`), plus built-in Site Tweaks (`Hide YouTube Shorts`, `Hide YouTube Comments`, `Hide Reddit Promoted Posts`) in Settings > `Site Tweaks & Boosts`, automatically applied on page load finish.
  - Verified: 496 headless checks (0 failed), 40 PHP files analyzed, compiled `host-macos.mm` & signed `spaces` CEF two-process lifecycle 0/0 (319.5 MB). Interactive Zap element picker & GitHub PR Live Folders remain separate enhancements.
- [x] M3.13 Custom Keyboard Shortcuts, Floating/Docked PiP, Link Preview Card & Page Screenshot Capture (MyPHP AppKit/CEF + PHP; ref: Nook v1.7.0 `KeyboardShortcutManager`, `SidebarPiPPanel`, `LinkPreviewCard`, Portrait Capture):
  - Custom Keyboard Shortcuts (`BrowserShortcuts`, `BrowserPreferences::$shortcutsJson`): 17 actions rebindable in Settings > `Keyboard Shortcuts`, strict modifier+key validation, conflict detection, `Reset All Shortcuts`, live native menu bar refresh (`App::setMenu()`).
  - Floating & Sidebar-Docked Picture-in-Picture (`togglePiP`/`setPiPMode`/`closePiP`, `Cmd+Shift+V`): live background tab video/page docked in sidebar (`#sidebar-pip-panel`) or floated in corner (`#floating-pip-panel`) with Dock/Float switch, Return to Tab, and Close.
  - Link Preview Card (`BrowserLinkPreview`, `#link-preview-card`): cookie-free 64 KB metadata fetch (`<title>`/`og:description`), 340pt preview card with `Open in Peek` and `Open Tab`.
  - Native Page Screenshot Capture (`myphp_cef_capture_png` in `host-macos.mm`, `Page::captureToFile()`, `File > Capture Page Screenshot…`, `Cmd+Shift+P`): native macOS `NSView` PNG capture with Save As dialog and Toast feedback.
  - Verified: 541 headless checks (0 failed), 48 PHP files analyzed, compiled `host-macos.mm` & signed `spaces` CEF two-process lifecycle 0/0 (319.5 MB).

### Phase D — Benchmarks & Production Release Qualification

- [ ] M3.12 performance benchmark & release qualification (in progress):
  - [x] Reproducible 1/10/50/100-tab UI & state scaling benchmark (`tests/bench_m312.php`, macOS arm64):
    - `1 tab`: UI frame p50 `1.33 ms` / p95 `1.35 ms`, switch `1.41 ms`, Command Palette search `0.004 ms`
    - `10 tabs`: UI frame p50 `1.55 ms` / p95 `1.65 ms`, switch `1.76 ms`, search `0.005 ms`
    - `50 tabs`: UI frame p50 `3.68 ms` / p95 `3.77 ms`, switch `4.25 ms`, search `0.023 ms`
    - `100 tabs`: UI frame p50 `7.13 ms` / p95 `7.40 ms` (<8.33 ms 120 Hz budget), switch `8.40 ms`, search `0.044 ms`
  - [x] Package budget & strict signing (`myphp build .`, macOS arm64): `AGC Browser.app` **317.9 MB** installed (down from M0 `364.1 MiB` / `367.4 MB`), **145 MiB** ZIP (down from `156.4 MiB`), **111.4 MB** `.dmg`, `codesign --verify --deep --strict` passed.
  - [x] Full signed CEF multi-process lifecycle regression: `spaces`, `saved`, `private`, `permissions`, and `auth` all passed with `handles 0, live handlers 0/0`.
  - [ ] Live multi-tab CEF process-tree RSS / idle CPU comparison against Nook, Chrome and Safari in an interactive desktop session.
  - [ ] Production macOS release gate: Apple Developer ID signing, notarization, live HTTPS Ed25519+bsdiff update feed, audited at-rest encryption and durable keychain authorization.

Gate: no sustained leak in repeated close/restore and long sessions; measured background resource bounds, responsive focus/overlays, and full signed macOS beta release.

## M4 — Desktop parity

- [ ] Windows amd64 and Linux amd64 CEF support in MyPHP, packaging and real systems testing.
- [ ] Shared PHP browser core and native UI with platform-specific HIG, DPI/IME, menus, accessibility, shortcuts and permissions.
- [ ] Evaluate default browser registration, import, URL associations, updater and rollback.

Gate: supported targets each pass browser, platform and package tests; no unverified parity claims.

## M5 — Extensions, AI, Automation & Mobile

- [x] M5.1 Browser Extensions (ref: Nook v1.7.0 `ExtensionManager`, `ExtensionsSettingsView`):
  - Manifest V2/V3 validator (`BrowserExtensions::inspectDirectory`), human-readable permission consent sheet (`#extension-consent-sheet`), symlink-safe staging into `UserData/Extensions/<id>`, per-profile shared/separate scoping, per-extension Private Window opt-in (disabled by default), Settings > `Extensions` management UI, and MyPHP CEF startup `--load-extension` bridge (`MYPHP_CEF_LOAD_EXTENSIONS` in `host-macos.mm` + `app.php`; CEF M158 Chrome Runtime removed legacy Alloy `cef_extension_capi.h`).
  - Verified: 528 headless checks (0 failed), 46 PHP files analyzed, compiled `host-macos.mm` & signed `spaces` CEF 0/0. Chrome Web Store direct install, `.crx` unpacking, extension toolbar popup UI, and hot-reload without restart remain separate enhancements.
- [x] M5.2 AI Sidebar Assistant (ref: Nook v1.7.0 `AIService`, `SidebarAIChat`, `SettingsAITab`):
  - Opt-in BYOK / local-model OpenAI-compatible client (`BrowserAIAssistant`: OpenAI, local Ollama `127.0.0.1:11434`, Custom; HTTPS or loopback HTTP only; API key kept in memory / `AGC_AI_API_KEY`, hidden in Private windows, disabled by default).
  - Trailing `#ai-sidebar-panel` (`Cmd+Shift+A`, `View > Toggle AI Assistant`) with message history, clear, and Settings > `AI & Developer` configuration.
  - Verified: 516 headless checks (0 failed), 44 PHP files analyzed, signed `spaces` CEF 0/0. Streaming SSE, MCP Client tool-calling, Tab Organizer & Look It Up remain separate follow-ups.
- [x] M5.3 Local DevMCP Server (ref: Nook v1.7.0 `DevMCPServer`):
  - Opt-in loopback-only (`127.0.0.1:47823`) JSON-RPC 2.0 MCP HTTP server (`BrowserDevMcpServer`, disabled by default in Settings > `AI & Developer`, `0600` 64-hex-char bearer token file with `hash_equals()` auth, regular windows only — never exposes Private windows).
  - Exposes `initialize`, `tools/list`, and `tools/call` (`list_spaces`, `list_tabs`, `get_active_tab`, `open_tab` with strict http(s) guard, `close_tab`, `switch_space`).
  - Verified: 516 headless checks (0 failed) covering 401/404/405/unsafe-URL rejection, `0600` token permissions, and full tool dispatch. Live external agent socket session verification remains separate.
- [ ] M5.4 Credentials/Autofill, Opt-in Sync & Codecs: audited credential management/autofill, privacy-preserving opt-in sync, and codec/DRM licensing evaluation.
- [ ] M5.5 Mobile Companion: iOS/iPadOS and Android companion using platform system WebViews, explicit capability limits and shared non-secret data.

Gate: individual security review and acceptance validation for each advanced feature.

## M6 — Arc Full Feature Parity & Native FFI Offloading

Baseline: extend beyond Nook v1.7.0 to cover full Arc desktop productivity workflows while keeping browser business logic in PHP and offloading measured CPU/memory hot paths to native C++/FFI.

- [x] M6.1 Arc Max / Tidy Suite & Full Media Mini-Player:
  - Media Mini-Player full playback controls (`myphp_cef_media_control` in `host-macos.mm`, `Page::mediaControl()`, `#media-controls-bar` Previous / Play-Pause / Next / Mute / Return to Tab) + Auto-PiP (`autoPiP` setting, skipping YouTube Shorts/TikTok/Instagram feeds).
  - Tidy Tab Titles (`BrowserTidy::tidyTitle`, `tidyTabTitle()` context action + Settings toggle) stripping unread counters & verbose site suffixes.
  - Tidy Downloads (`BrowserTidy::tidyDownloadFilename`, wired into `chooseDownload()` Save As default filename) renaming cryptic numeric/UUID/generic downloads from source page title.
  - Ask on Page (`Cmd+F` integrated `Ask AI` button & `#ask-on-page-card` streaming answer right under `#find-bar`).
  - Verified: 602 headless checks (0 failed), 51 PHP files analyzed, compiled `host-macos.mm` & signed `spaces` CEF two-process lifecycle 0/0 (319.5 MB).
- [x] M6.2 Multi-Window Live Workspace Sync:
  - Shared `BrowserProfiles` store + `BrowserApplication::broadcastWorkspaceChange()` / `BrowserState::syncFromSiblingWindow()` immediately invalidating and syncing sibling regular windows on Space/Pinned/Note mutations.
  - Verified: 610 headless checks (0 failed), 53 PHP files analyzed, signed `spaces` CEF 0/0.
- [x] M6.3 Built-in Notes & Easels (Arc Productivity Tools):
  - `BrowserNoteRecord` (`#[Index(['spaceId', 'updatedAt'])]`) + `BrowserNotes` (SQLite `FetchDescriptor` pushdown): per-Space local markdown Notes (`#note-editor-view`, `File > New Note`, `Cmd+Opt+N`) and card-based Easels (`#easel-canvas-view`, `File > New Easel`, add/remove link & text cards), persisted per Space and excluded from Private windows.
  - Verified: 610 headless checks (0 failed), 53 PHP files analyzed, signed `spaces` CEF two-process lifecycle 0/0 (319.6 MB).
- [x] M6.4 Site-Aware Live Favorites & Live Folders:
  - `BrowserLiveFeeds` + `BrowserPreferences::$liveGithubRepo`: opt-in GitHub Pull Requests Live Folder (`owner/repo`, `GITHUB_TOKEN` optional) rendered in sidebar with open PR count badge, manual refresh, and one-click PR opening; configured in Settings > `Site Tweaks, Boosts & Live Folders`.
  - Extracted standalone modal overlays into `BrowserOverlays` (resolved PHP 8.6 JIT SIGSEGV on oversized single closure in `view.php`).
  - Verified: 614 headless checks (0 failed) under `opcache.jit=1255`, 55 PHP files analyzed, `AGC Browser.app` (318.0 MB) & `.dmg` (111.5 MB) strict deep codesign passed.
- [x] M6.5 Measured PHP → Native FFI Performance Offloading & Cache Polish:
  - Offloaded `BrowserFilterLists` (100k-line EasyList/uBO network + cosmetic rule parser) to C++/FFI (`host-macos.mm` `myphp_cef_filter_*`): **34.32 ms → 23.40 ms** and **17.0 MB → 0.0 MB PHP heap** (direct IO-thread sync, zero FFI string marshaling).
  - Offloaded `BrowserThemeTexture` (4 noise tiles: grain/sand/denim/tweed) to C++/FFI (`myphp_cef_generate_noise_tile`): **43.19 ms → 14.90 ms** (**2.9× faster**).
  - Memoized decoded JSON preferences in `BrowserProfiles`: 7,000× getter reads **1.67 ms → 0.20 ms** (**8.35× faster**, zero per-frame `json_decode`).
  - Verified: 592 headless checks (0 failed), 50 PHP files analyzed, signed `AGC Browser.app` (318.0 MB) & `.dmg` (111.5 MB) built, `spaces` CEF two-process lifecycle 0/0.

Gate: each M6 milestone passes headless UI tests, real signed CEF lifecycle probes, and before/after measured benchmarks for every FFI offload.

## Security and releases

All third-party webpages are untrusted. No native application bridge or filesystem privileges are exposed to them. Chromium sandboxing, security updates, verified distribution artifacts and license compliance are release requirements. No unsupported Chromium build is shipped for daily use. Product releases are independent of framework releases and depend on tested versions.

No estimated dates or speed claims before measurements. Update this document with concrete results as each gate is completed.
