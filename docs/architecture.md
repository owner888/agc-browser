# AGC Browser — Architecture and decision log

## Product and framework boundary

AGC Browser is the product repository: PHP application state, native views,
workspaces, profiles, persistence, product branding and releases. The reusable
CEF runtime, platform host, FFI and packaging belong to MyPHP. This avoids
coupling product workflows to platform-specific browser engine glue.

## Technology decisions

- PHP 8.4+/8.5, MyPHP SwiftUI-style native UI and Automatic Observation.
- MyPHP Data/SQLite for persistent product models; native engine handles are
  not persisted. Use stable identities for tabs and workspaces.
- Chromium via optional CEF integration on desktop, not system-WebView fallback.
  Start with macOS arm64, then Windows and Linux. The separate iPadOS target
  explicitly uses the platform WKWebView. Arc and Nook are interaction and
  architecture references, not code or branding to copy.
- No external web content gains access to PHP IPC, filesystem or FFI. Keep
  renderer sandbox, site permission decisions and profile separation intact.
- Depend on a verified MyPHP release for product builds. Development uses the
  measured source checkout (at least `5b32a5a5`) until the next qualified release.

## M0 observations

The pinned CEF 158.0.7 SDK and stable C API 15800 have been verified via PHP FFI.
The native sandbox-first helper and Cocoa/CEF test host compile, and an ad-hoc
signed development bundle passes signature checks. The old copied-PHP test bundle stalled at AppKit/TCC and an unbundled
attempt failed CEF sandbox setup. M0.3 uses MyPHP's real static launcher in
an ordinary temporary directory; GPU and utility children launch, but the
remote session stalls during CEF's AuthenticationServices passkey query.
A normal packaged MyPHP control reaches App::whenReady and quits. This
does not establish a working browser. In M0.4 an interactive Mac reported
CEF initialization and browser creation, then exit before page callbacks.
MyPHP corrected extra releases of transferred C API references and isolated
the OSCrypt keychain identity. In M0.5 the corrected static bundle passed
interactive CEF init, local title/load and clean shutdown. Three sequential
browser lifetimes reached their close callbacks at `fa1869ff`, but final
CEF teardown exited 2 after the Chromium watchdog. The test's isolated
keychain prompt also appeared; causality is unverified. `smoke-diagnostic`
records own handler counts and samples stalled shutdown. M0.7 on
`1207f8e1` passed all three lifetimes and final shutdown with own handlers
zero after the test keychain was denied. Password storage encryption was
unavailable in that fixture; not a production credential acceptance.
The earlier watchdog failure remains recorded. M0.8 shows the actual
MyPHP sidebar and CEF page with committed Chinese/English input, and clean
manual shutdown. An explicit under-Metal composition experiment with a
native sheet was observed over CEF in M0.9 and accepted native input.
Live resize failed; MyPHP's revised prototype places both native frames
on the same presentation turn rather than a timer. The developer confirmed
native placement and sheet interaction, but CSS viewport updated only
when the drag ended. MyPHP M0.10 replaces its PHP CEF polling with the
native external message pump and stops PHP polling after page load.
The external pump interactive smoke at `cd9fd630` passed with zero PHP
loaded-state polling, matched native resize and clean shutdown. The 28.78 s
interval included resize interaction, not an idle CPU benchmark. MyPHP M0.11
adds a 15 s automatic idle and observed helper cleanup test, passed at
`8f378b9f`: zero loaded PHP polls, main CPU ~2.03% of one core, sampled
RSS sum 647.4 MiB mean, seven observed helpers gone, renderer sandbox
initializer marker captured. M0.12 adds local navigation/back/forward/reload
prototype; the developer confirmed live CSS viewport and navigation
back/forward/reload/shutdown passed at `37e88a23`. M0 measured feasibility
passes. M1.1 replaces native singleton state with per-page handle ownership;
the two-page smoke passed on `d7222b2e`. M1.2 adds typed PHP runtime and
PageHandle wrappers for the verified native ABI; both multi/navigation
interactive regression tests passed at `a08f3d43`. M1.3 adds ordered native
per-page event queues and typed copied PHP events; both interactive tests
passed at `e9d08ec6`. M1.4 coalesces native post-pump wakeups into later PHP
page listeners rather than polling events; built, interactive regression
pending at that stage. `12719f1c` multi-page event dispatch/shutdown passed,
navigation events and page close passed but final teardown watchdog exit 2.
Targeted `646e226e` diagnostic passed after prompt denial; developer
confirmed missed prompt on the adverse run. M1.5 adds an explicit fresh
local fixture-keychain test double (smoke-only build, real keychain remains
default), not production credential storage. Public adapter, sandbox policy
and real production credentials remain M1 gates. M1.5 `524d0130`
prompt-free local fixture passed. M1.6 builds a restricted `WebEngine::Chromium`
preview via the public `Window::newWebView`/Page API and real clip placement;
only untrusted local fixture documents, no bridge/external requests/popups.
Interactive `647d4c55 smoke-api` passed. M1.7 adds explicit restricted
HTTP(S) with real keychain, native scheme/file/permission/popup guards and
real HTTPS public API smoke; passed at `33c58b2c`. M1.8 normal opt-in
`chromium:true` static/ad-hoc CLI packaging and app bootstrap built and
signed; developer's interactive `5b32a5a5` example passed automatic
bootstrap, HTTPS and automatic shutdown with `0/0`, no keychain prompt
observed. Stable signing, persistent profiles and full production permissions
remain unqualified.
Renderer isolation and stable signed credential storage remain to be verified. The interactive smoke-build
artifact and runtime evidence are recorded in the framework roadmap.
The measured M1 engine foundation now supports a limited product integration
prototype. No production release or full M2 gate is implied. See the
[MyPHP integration roadmap](https://github.com/owner888/myphp/blob/main/docs/browser-roadmap.md)
for the detailed build commands and evidence.

## M1.9 — First AGC Browser application

The existing project gained its boot file from `myphp create`, keeping the
project-owned roadmap and decisions. `myphp.json` opts into Chromium static
packaging. `BrowserTabs` owns pure stable tab identities/history flags;
`BrowserState` owns one real public MyPHP WebView per tab, updates title/URL
and navigation flags from Page events, and destroys views before removing
items. Native UI uses NavigationSplitView with data-bound ListView rows,
sidebar accessory and toolbar. A first headless test exposed that mixing
button/static children into a split sidebar did not update selection; use
data-bound ListView and the native bottom accessory instead. Address entry
accepts only HTTP(S) (or blank), no search or credential URLs. Views do not
perform I/O during build; native create/destroy/navigation actions are deferred
to App::later. No persisted browsing data or credentials; use stable IDs now
and add Data models only with the M2 storage task. Model/UI checks passed and
normal static ad-hoc build/signature passed at 364.1 MiB; interactive product run initially showed real Google and native toolbar/sidebar;
startup logs passed, final shutdown not yet observed. Google language follows
site localization; optional on-device-model adapter warnings were nonfatal
in the observed visual run. Use the verified source CLI, not an older SDK.

M1.10: screenshot's data-list selection was a full-width accent. Use tagged
source-list rows with `Each` and root `onChange` (sidebar modifiers would
switch to data-list layout), native bottom accessory and standard sidebar
visibility. Native menu accelerators replace toolbar-only shortcuts so page
focus does not hide app commands. Cmd+L uses FocusState; MyPHP now explicitly
resigns false bindings and returns AppKit focus on a native true request.
Headless UI/model/focus pass, actual tabs/menu/keyboard/quit retest pending.
The next rebuild hit CEF singleton forwarding while an existing profile was
in use and the old runtime threw a generic init error. MyPHP now handles the
normal early exit and existing-window activation and refuses replacing a
running app bundle. Quit normally before rebuild; no profile deletion or
helper termination used. Actual retest pending at that stage.

M1.11 screenshot shows corrected neutral rows and two tabs; Cmd+Q timed out
because CEF close was synchronously awaited inside AppKit termination.
Framework now defers native window/quit until async child acknowledgement,
with strong native ownership and no nested wait or force release. Product
maps about:blank to a New Tab title/native empty state with no phantom load.
Headless and build pass; actual AGC multi-tab quit retest passed with
zero handles/live handlers. M1.12 uses the new real CEF loadingChanged
Page event, Stop/Reload toolbar, force refresh and zoom via existing
Menu::nextZoom/Page factor API. Per-tab model records actual engine zoom,
not a guarantee of per-origin isolation. Headless/build pass, public controls
and interactive product regression pending. Subsequent feedback: zoom was
intermittent and Stop could remove visible content. Native menu zoom roles
supply Cmd+= and use CEF native step commands. Stop/Reload binds the action
shown at click time and the tab id, never replaces Stop with a reload based
on a later loading query; only document commits update the displayed URL,
so canceled loads retain the existing view. Actual factor and stop state are
logged without URLs. MyPHP provides `smoke-stop` for a slow committed local
fixture; native and product retests remain pending. The developer then confirmed rapid
zoom stepping and unchanged URL on Stop, but reported delayed whole-page
appearance. `showWeb` denotes presentation intent; mount the selected
WebView when navigation is requested, independent of committed URL and
loading. A late blank commit/cancellation no longer hides it. Privacy-safe
logs distinguish native surface placement from commit/finish. The green
then delayed blue loopback fixture and `smoke-progressive` check rendering
opportunity before EOF. The developer's MyPHP macOS `smoke-progressive`
actually passed: surface visible before navigation, early animation frames
while loading, completion about five seconds later and zero handles/live
handlers. The developer then confirmed actual progressive paint and Stop retention;
surface shown ~27 ms from navigation request, before commit, and reload
completes after the fixture's five seconds. New M1.13 report: cold launch
window stays behind until Dock click. Start hidden, show on `App::later`
after first `readyToShow` frame, log active/key lifecycle, use MyPHP's
modern macOS activation method. No always-on-top or repeated focus requests;
actual cold-launch retest failed (`active=no, key=no`). The CLI now uses
normal LaunchServices `open -W -n` foreground launch of the exact bundle
with separate temporary console logs and graceful Ctrl+C (if pcntl)/Cmd+Q,
not a direct terminal child binary. Developer retest passed foreground,
console forwarding and normal shutdown: app/window became active/key
following the keychain prompt, zero handles/live handlers and shell return.
Ctrl+C-specific and production keychain/security checks remain pending;
LaunchServices status is not the app exit code.

M1.14: `NavigationInput::resolve` is the omnibox policy, sends only ordinary
search text as one encoded Google query; `url` stays strict for app-owned
navigation, rejects unsupported schemes and credential URLs. Bare host/port,
IPv4/IPv6 and Unicode domains use direct navigation. PHP parse_url in the C
locale may replace Unicode host bytes, so classify the raw authority while
checking port/structure with parse_url. `BrowserTabs` stores pending and
current URL independently, display follows pending until commit/Address,
late initial blank events do not erase it, active address edits are not
overwritten, Stop/failure clears pending. CEF Address is separate from commit,
updates SPA/fragment/history without document reset; initial blank load is
not requested twice. Headless 53 checks, build and local fixture HTTP pass;
real GUI/search/redirect/SPA/fragment and focus regression pending. The
developer's screenshot then confirmed direct navigation, Chinese/English
Google search and final HTTPS address; local SPA/fragment checks remain.

M1.15 routes MyPHP `newTabRequested` on a later turn only if the source is
still selected/live. Native CEF never allows actual popup creation, only
remote main-frame user-gesture HTTP(S) URL requests for tab/new-window
dispositions. New independent WebView has no opener or form/POST replay.
Foreground selects the new tab; background preserves source selection and
address draft. No automatic popup, unsupported URLs, iframe or resize popup.
58 model/headless checks and compile/signature pass; actual fixture link
routing/denials and clean shutdown remain pending.

M1.13 reopened: developer's later LaunchServices run initially active, then
no/no at first frame, keychain denial and Dock click needed again. Launch
code unchanged from earlier success. Reference Nook normal WindowGroup and
window-registration lifecycle (WKWebView, not CEF); no copied GPL code.
AGC eagerly created a hidden CEF page for the native blank tab before first
window show: plausible authorization/activation race, not proven sole cause.
Untouched New Tab is now logical PHP only; initial model before normal window,
first actual navigation creates the view in the same ID and attaches listeners
before loading. Close blank without native handle; background/real tabs retain
behavior. First-frame/active/resign/key logs, LaunchServices unchanged.
64 headless checks and signed build pass; repeat cold launch, first navigation
and close regression pending. No security/authorization shortcuts.
Developer then confirmed foreground works and `_blank` opens. Known target
was briefly labeled New Tab because logical blank was created before URL
state. Nook normal URL-open uses host/full URL fallback; its native WebKit
popup adoption differs. AGC URL-only route now uses full destination URL
before native creation/load, `titleIsFallback` distinguishes actual title,
late blank/empty title cannot erase it, address update changes fallback only,
cancellation retains real title, native failure restores previous state.
73 checks/signed build pass; developer confirms actual title transition,
broader regression pending. Developer next reported disabled Back/Forward
had hover face. Root cause shared MyPHP icon-only Button omitted disabled
environment; fixed hover/press/action at framework, existing tip guard
retained. 417 framework checks and benchmark pass; real hover retest.
No changes to engine or permissions.

M1.16: independently implement Nook-like window find lifecycle (native CEF,
not its JavaScript). `FindState` tracks current tab, query/case and monotonic
request generation, discards late results, disables next/previous until
final match count, retains query across real tab switch and clears old page
highlights; blank/close resets immediately. Native find bar in page detail,
stable count, focus handoff and Cmd+F/G/Shift+G/Escape/Enter; dynamic menu
items disabled when unavailable. Page commit invalidates, finish re-searches.
Framework `findInPageAsync` native callback, no PHP bridge. 82 product checks,
747 framework checks/compile/signature; real smoke/highlight/IME, shortcuts
and tab/close regression pending. Actual screenshot then showed count 4/37
and highlights but no scroll on Enter. Upstream CEF M158 #4372 confirmed:
Chromium added scroll_to_match as fifth arg; pinned CEF Find passes old false
in that position. No app callback/keyboard fix can correct the binary;
keep native search, no emulation/downgrade. Framework `smoke-find-scroll`
requires ordinal plus real synthetic scrollY changes down/up. Block scroll
acceptance until fixed SDK or approved source build, not count-only pass.

M1.17: reference Nook context-specific groups and owner routing, use CEF's
native hit-test/edit flags and AppKit menu instead of JS payload. Framework
clears unsupported defaults, provides page/history, link/image URL copy and
background open, selection/edit commands; no native popup or unqualified
save/inspect/print. Product's existing newTabRequested listener enables
open-in-tab; first/last listener sets native opt-in, callback creates tab
on later App turn with existing source guard. Explicit native clipboard
copy only, no URLs logged. 556 framework/82 product checks and signed build,
fixture HTTP pass; developer confirms actual menu normal, detailed teardown pending.

M1.18: reference Nook DownloadManager lifecycle, sanitize filename before
system Save As. CEF willDownload opts in, requires approved HTTP(S) user GET
or native Save Link As, explicit path (empty default). Progress snapshots
update independent session DownloadStore by native ID/source, terminal
cannot regress. Sidebar Downloads/Cmd+Shift+J, pause/resume/cancel,
completed reveal only when quarantine verified; no execute. Keep source
and app open while active/pending; framework forced close cancels native
callbacks. Future independent downloads/history/media saves and production
security gates not claimed. 95 product/803 framework checks, compile,
signature/slow 8 MiB text fixture pass; actual Save As, file/quarantine,
progress/control/quit and handler cleanup pending. Developer reports success
and screenshot shows actual 7/8 MiB progress; terminal/quarantine still
separate checks.

M1.19: reference Nook live/cache/globe and bounded cache. CEF opt-in
`faviconChanged` supplies cookie-free bounded native PNG with document URL;
product origin session LRU 200 and digest reuse, fiber decode with tab token
and origin guard. No disk/profile sharing. Initial HStack icon row broke
native tagged sidebar selection in headless test; MyPHP extends `Label`
bitmap image and native sidebarItem, so product retains existing HIG and
selection. 703 framework/105 product checks, bench/build/PNG fixture pass;
actual favicon/switching and native callback teardown pending. Developer
reported first navigation SIGSEGV-like exit after web commit. MyPHP found
queued ObjC++ block captured const shared_ptr reference to transient handler;
standalone native repro crashed, by-value retained page and passed. Fix
framework queue ownership, smoke-only actual host probe and privacy-safe PNG
breadcrumbs. 704/105 checks/signature pass; exact crash report absent, real
navigation/favicon/exit retest pending.

Developer macOS retest: no crash, real sidebar icons, icon changes, multi-tab open/close and quit all normal. `smoke-favicon` on real test keychain passed queued ownership, two distinct document PNGs, shutdown handlers 0/0 and GUI smoke. Keychain authorization was canceled (-128), so encryption remains unverified; globe fallback was not explicitly retested.

New Tab keyboard regression: developer reported Cmd+T followed by Cmd+V only works after clicking the address field. A reused address node can retain a true FocusState without issuing a new native request (reproduced headless); a hidden web view can also leave AppKit's first responder outside its clip. Key the address field by tab ID, and honor explicit native requests by making the content view first responder when needed, independent of the old web view's keyboard ownership. Ordinary redraws do not reclaim focus. 588 framework/109 product checks, analysis and signed macOS arm64 build pass; developer confirmed actual macOS Cmd+T/Cmd+V retest passed after updating to MyPHP `7ecfca3f` and AGC Browser `67005e2`.

M1.20.1 — Default persistent site data: reviewed Nook develop `d4cc502` [Profile.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/Profile.swift), [BrowserConfig.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/BrowserConfig.swift), TabsController `profile(forSpace:)` and TabsController+Intents `setProfile`. Stable store identity belongs to the space/profile, not the tab; private windows own ephemeral stores; changing store unloads the old page; cleanup must cover every storage type and not delete a shared store. Nook fixed restart sign-out by serializing WebKit session cookies; do not copy that workaround. CEF M158 `cef_types.h` explicitly says empty `cache_path` makes the global context incognito even with `root_cache_path`. Set both paths to the same app root for remote mode and enable native `persist_session_cookies`. Bundled root moves from evictable Cache to `App::path(PathName::UserData)/Chromium` (Application Support); leave old installation-only data untouched, quit old build before updating. Local-only fixture context stays ephemeral. No export of cookie values, mock keychain or crypto bypass.

Add `smoke-profile`: same signed bundle and loopback origin, separate seed/restore/empty processes; HTTP-only expiring cookie, HTTP-only session cookie, LocalStorage, page-produced 3-bit title, clean shutdown. First actual Mac mini run seeded all 3 but restored `001` with encryption unavailable; rerun confirms `111` seed, `001` restore, `000` different fresh root, seed/empty handlers 0/0. Overall smoke fails correctly. LocalStorage persistence and clean-root isolation observed, cookie persistence and encryption not qualified. Real test keychain authorization in a logged-in desktop session must be retested; no real account input. 466 framework checks, 109 product checks, native build/ownership probe and signed app pass. Multi-profile API, ephemeral private browsing, clear-data API, session tab restore and production signing remain open.

Developer MacBook Air real-keychain retest on `9d07d25c`: seed 111, restore 111, separate empty root 000, all handlers 0/0, `CEF persistent profile smoke passed`; no encryption-unavailable messages in the supplied log. The three independent processes each request access and newly built ad-hoc test bundles lack a durable signing identity, so repeated OS password prompts are expected with per-access approval. This verifies synthetic cookie/LocalStorage restoration, not encryption at rest, production stable signing or persistent authorization. Do not bypass consent or widen keychain ACLs.

M1.20.2 — Current site data: reviewed Nook [NookCommands.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/App/NookCommands.swift) Clear All Website Data, [Profile.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/Profile.swift) clearAllData, and [Spaces.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookUI/Sources/NookUI/Settings/Spaces.swift) profile data action. WebKit's allWebsiteDataTypes avoids missing storage classes; CEF request context only directly exposes individual operations such as cookies/HTTP cache, not an equivalent generic site-storage clear. Independently use fixed Chromium [Storage.clearDataForOrigin](https://chromedevtools.github.io/devtools-protocol/tot/Storage/#method-clearDataForOrigin), storageTypes all, with CEF's canonical HTTP(S) origin and actual main frame origin comparison against the app-confirmed URL. No generic DevTools interface, port, result body or PHP bridge; one pending token per page, native observer owned until close, result/detach/timeout/close completion on later PHP turn. `Page::clearSiteData($url, $completion)` is Chromium-only; false means not confirmed, not necessarily no changes. Product Privacy > Clear Current Site Data… displays origin only, native destructive confirmation default Cancel, rechecks selected page/downloads and reports acknowledgement. Warn about shared domain cookies and live pages re-creating data; no automatic reload, unsupported claims of all partitions, HTTP cache, history, downloads, all profile data or forensic erasure.

Native `smoke-site-data` passed twice on Mac mini (favicon smoke regression also passed): same process two independent loopback origins (localhost and 127.0.0.1), each seeded HTTP-only persistent/session cookies, LocalStorage, IndexedDB, CacheStorage, Service Worker. Stale origin and duplicate pending requests refused. Cleared target `000000`, untouched other `111111`, shutdown handlers 0/0. Background encryption unavailable still logged, so deletion across encrypted restart not verified. 485 framework/109 product checks, analysis and native signed build pass. Developer interactive macOS log on `017fa820`/`288240c` confirms first navigation and `Browser site data clear acknowledged` after the menu interaction. Developer subsequently confirmed cancellation preserved Site 111111 and confirmed clear followed by /site-check displayed Site 000000. Interactive synthetic site-data gate passed; encrypted restart deletion remains a separate qualification gate. Profile-wide complete clear/reset requires its own gate; do not call cookie/cache-only removal a full reset.

M1.20.3 — Full default profile reset: revisited Nook Profile.swift `clearAllData`, NookCommands.swift `Clear All Website Data`, and TabsController+Intents.swift store deletion at `d4cc502`: Nook delegates to WebKit allWebsiteDataTypes and respects shared-store ownership. CEF M158 has no equivalent profile-wide complete website-data API; per-origin CDP and cookie/cache-only operations cannot prove all storage was removed. For the single current persistent CEF root, independently implement a deliberately broader reset of the entire engine profile (website storage, cache, engine settings, other profile data), not app settings or downloaded files, legacy Cache root or OS Safe Storage key. Trusted app calls `Profile::resetOnQuit()` after explicit destructive consent, then requests normal `App::quit()`; reset is in-memory only, survives asynchronous close retries, can be canceled with `cancelResetOnQuit`, and never runs on abnormal exit. After native `cef_shutdown()` succeeds and page/handler counts are 0, acquire exclusive lifetime guard before moving the exact root to reserved sibling `.reset-retired` and recursively unlinking it without following symlinks or crossing filesystems. Every new remote runtime holds a shared guard outside the root before CEF startup through shutdown, allowing normal CEF singleton forwarding but refusing reset/start overlap. Older non-cooperating preview builds must be quit and not relaunched against the same root during reset. On failure no false success; an interrupted retired root is unavailable to Chromium and reported incomplete, only another explicit reset retries its removal. Atomic compact result outside the root, `takeResetResult()` reports completion/failure once (retired remnants continue to warn); no path/credentials in status. No secure-erasure guarantee.

Product Privacy > Reset Browser Profile and Quit… explains scope, closes all tabs only on confirmation (default Cancel), guards downloads and pending current-site cleanup, exposes Cancel Pending Profile Reset when quit is delayed. Next launch reports result after first frame; no automatic relaunch. Debug-only `--profile-fixture=<16 lowercase hex>` isolates UserData/Cache/Logs under a token-specific temporary directory; window title identifies fixture, same token for restart, ordinary app data untouched. `smoke-profile-reset` passed twice on Mac mini (site-data smoke regression also passed), seeded Site 111111, exercised cancel and refused shutdown with live page, then completed shutdown/removal, verified retired root absent and sibling fixture settings preserved, reopened same root in new process Site 000000, consumed success once, handlers 0/0 both. Background keychain encryption unavailable; test is synthetic and not forensic or production signing qualification. 498 framework checks including 13 lock/symlink/interruption/result checks, 109 product checks, analysis and signed build pass. Developer macOS screenshots after `9c72c38f`/`5bcba92` show the next-launch successful reset dialog and /site-check title Site 000000. Interactive normal reset/reopen with synthetic data passed; explicit cancel/pending-cancel UI and duplicate instance regression remain separate checks. Multi-profile and private context ownership follow separately.

M1.20.4a — Named persistent profiles: revisited Nook `d4cc502` [TabsController.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/TabsController.swift) profile(forSpace/session), [Profile.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/Profile.swift), [Spaces.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookUI/Sources/NookUI/Settings/Spaces.swift) profile picker/rename and TabsController+Intents setProfile: stable store identity independent of name/space/tab, sharing is intentional, a changed store requires unloading the page. Implement independent CEF RequestContext per opaque 32 lowercase hex ID; default null keeps the old global root, named context cache_path is direct `profile-<id>` child of the locked root, no caller path or symlink, persist_session_cookies. First actual synchronous context + browser creation failed (context still initializing); fix native `on_request_context_initialized` verifies exact cache path and no storage sharing with global or ready peers, then `Profile::prepare($id)` waits in App::go/whenReady Fiber, not nested Cocoa. `WebViewOptions(chromiumProfile: $id)` requires prepared remote named context, fails instead of falling back; system and local-only unchanged. Native registry owns contexts until all pages close, release before CEF shutdown and count context handlers. Product MyPHP Data `profiles.store` outside root keeps only stable ID/name; default original is implicit. Native Profiles menu creates, switches to existing matching tab or fresh blank, renames named stores; tab ownership immutable, Cmd+T and accepted link requests inherit source store, async selection generation avoids late switch. Sidebar prefixes named profile, favicon LRU key includes store ID. Full reset menu explicitly resets Default and all named data, retaining app metadata names; deletion of an individual named profile and private windows remain unimplemented. No Spaces or credential export yet.

Actual `smoke-profiles` passed after async fix: same loopback site default 111111, A empty then 111000, B empty then 001000, second A view shares A; clearing A from second view clears A's other view, default/B unchanged, re-seed A. All handlers 0/0. `smoke-profiles-restart` seed passed, Mac mini restored default 001111/A 001000/B 001000 with encryption unavailable, so separate non-cookie stores persist but full cookie restart correctly fails; test on real desktop keychain remains pending. `smoke-profiles-reset` passed all three populated contexts → root removed, sibling preserved, all three 000000 after fresh launch, handlers 0/0; default-only reset regression passed too. 870 framework checks (343 relevant API/Data + 527 build/declarative/memory), 122 product checks including disk metadata reload, immutable tab/profile routing, label and favicon scope, analysis and signed 367.3 MB macOS build pass. Developer MacBook Air product retest on `6ed92718` / `5f2bcfb` confirmed all requested steps passed: Default 111111, create Work, Work initially 000000 then 111000, Cmd+T in Work shares 111000, switching Default retains 111111, same fixture relaunch retains Work metadata and both stores' data under real keychain consent. This qualifies the two-profile synthetic interactive restart, not a separate three-context automated desktop smoke, rename interaction or production static encryption. No production at-rest encryption or cross-platform claim.

M1.20.4b — Reset/delete one named profile: revisit Nook `d4cc502` TabsController+Intents `setProfile`, `deleteSpace`, and TabsController `forgetProfile`: end/unload pages using the old store, only clear an unshared store, remove its metadata in coordination with the lifecycle. CEF named contexts are retained for the process; no live SQLite/storage deletion or guess at Default's internal path. `Profile::resetNamedOnQuit($id)` keeps the identity; `deleteNamedOnQuit($id)` requests removal of its catalog entry only after a successful result. One in-memory operation at a time, existing cancelResetOnQuit cancels either all or named request, normal App::quit and zero native handles/handlers before exclusive lifetime lock. Retire/delete only `profile-<id>` direct child; reject symlink/mount, unused identity is an empty success, other stores/root untouched. Write pending incomplete result before rename and success afterward, external token/id/deleteIdentity/completed marker. On next launch recheck target/retired absence (stale success downgraded), block reopening an unacknowledged completed target, incomplete retired data requires explicit retry. `namedResetResult()` non-consuming; app `BrowserProfiles::applyNamedResetResult` idempotently saves successful delete to Data, then `ackNamedResetResult($token)`; failure or abnormal exit never deletes metadata, DB failure leaves result for retry. No generic path deletion and no individual Default deletion. Product Profiles > Reset Profile Data… / Delete Profile… named submenus, default Cancel, guards active downloads/current-site clearing, explains all tabs close for engine shutdown, others/settings retained. Reopen manually, show result; no claim of erasing keychain or external downloads.

Actual self-tests on Mac mini: `smoke-profiles-named-reset` passed three independent processes with synthetic non-cookie storage (real keychain unavailable, no bypass): default 001111/A 001111/B 001000; A reset -> 000000, default/B unchanged; re-seed A then delete, default/B unchanged, target/retired absent, sibling settings preserved, handlers 0/0 each. `tests/profile_lifecycle_smoke.php` in AGC Browser builds a separate signed scratch app with the actual product BrowserState, BrowserProfiles/Data, view and bundled App::run; `profile_lifecycle_app.php` drives the confirmed action boundary, real App::quit, result/catalog acknowledgement and three fresh processes against an isolated root. Passed twice: Default/Work/Personal seeded; cancel pending, Work reset -> 000000, Work identity kept; reseed then delete -> target removed, Data initially kept until result, save removes only Work, replay safe, Default 001111 and Personal 001000 after both restarts; all three normal bundled shutdown 0/0, result ACK consumed, external fixture settings kept. 689 framework checks (32 profile fs/lock/result assertions), 126 product checks, analysis/signed product build and all-profile reset regression pass. Desktop visual dialog/click/cancel and encrypted Cookie deletion/preservation across restart remain distinct gates; the automated lifecycle passed without asking developer to repeat it.

M1.20.5 — Private windows: reviewed Nook `d4cc502` Profile.swift createEphemeral/destroyEphemeralDataStore and TabsController.swift attach/detach/profile(for session): a private window owns its temporary tree and data store, ends its private pages on close, never mirrors into saved regular window state. Independently introduce `PrivateProfile::create()` in App::go/whenReady and `WebViewOptions(chromiumPrivate: $context)`; mutually exclusive with named persistent ID, remote preview only, no fallback. CEF creates a separate zero-initialized request context with empty cache_path and no session-cookie persistence; verify actual path empty and no sharing with global/ready peers after async init. No ProfileDirectory creation or persisted ID. Share the object only within one private window. `close()` immediately refuses new pages, native release waits until all page handles of that context acknowledge and are released, even if owner closes early; release registry ref/erase, no forced CEF teardown; normal shutdown releases any remaining owners. Product BrowserApplication owns one regular window and separate private BrowserState per window (own tabs/address/find/download session/favicon cache and explicit memory-only metadata); File > New Private Window (Cmd+Shift+N), New Window opens/focuses regular. Private blank and [Private] sidebar marker, persistent profile menu/actions disabled, no private catalog entries. Capture actual window owner at menu click before deferring, focus-specific Find menu; reject stale regular Profiles submenu from private owner. Window::closed after native acknowledgements drops state and closes private context, all-window download guard on App quit; regular window can close/reopen while private remains. Saved files, OS/network/service traces and installation data outside the private store are not erased or promised absent; no claim of anonymity or forensic wiping.

Self-test evidence on Mac mini: `smoke-private` actual same-origin default 111111, private A 000000 then 111111, A2 shares, B initially empty then 001000, close A with live pages refuses new page but retains owner until acknowledgment, B/default unchanged, new C 000000, private registry and handlers return to baseline while regular page remains alive, final handlers 0/0; no named child directories. `php tests/profile_lifecycle_smoke.php ../myphp private` signed separate product app uses actual BrowserApplication menu and view; two processes, passed twice. Programmatically dispatch real Menu::clicked New Private Window/New Tab/address/Close Tab/New Window to actual window owners, reject stale regular profile submenu from private; actual distinct native windows, private A/B isolation and same A tabs, A close leaves B/regular, fresh C empty, close all private handlers returns baseline, close normal with D open and reopen normal, then quit. Restart verifies Default 001111/Work 001000 preserved (non-cookie fixture), new private 000000, only Work metadata/directory, no private named directory; bundled shutdown 0/0 both. Background encryption unavailable for regular stores (existing gate); private in-memory Cookie/LocalStorage/IndexedDB/CacheStorage/SW tested, not at-rest encryption or external trace audit. 720 framework/130 product checks, analysis, signed 367.3 MB product build, named profile lifecycle regression pass. Automated lifecycle/actual menu handlers verified locally; physical keyboard shortcuts, visual desktop and live private link/download interaction remain separate, no need to repeat automated steps on developer machine.

M1.20.6a — Site permission policy: reviewed Nook `d4cc502` [PageSession+UIDelegate.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/PageSession+UIDelegate.swift) media authorization (quiet pages deny, combined camera/mic every part must allow), NookSettingsService/SitePermission.swift host policy. Use Chromium's native per-RequestContext settings, not a duplicate global host-keyed app grant table. Pinned Chromium [content_settings_registry.cc](https://chromium.googlesource.com/chromium/src/+/refs/tags/158.0.8127.108/components/content_settings/core/browser/content_settings_registry.cc) registers geolocation/camera/mic top-origin scopes and notifications requesting-origin scope, unsyncable ASK defaults. `Page::setPermissionHandler` explicit opt-in, bool or typed PermissionDecision Allow/Deny/Dismiss (system bool compatibility); default new prompts denied, no PHP in CEF callbacks. Allowlist camera/mic device masks, geolocation, notifications; refuse screen capture, local network, file system and every other mask; secure HTTPS or explicit loopback HTTP only. Bound one native pending token per page, retain media/prompt callbacks, dispatch on later PHP turn/Fiber, query still pending, remove before native continuation, cancel on navigation/commit, engine dismissal, close and opt-out. Media requires main frame and exact origin; generic CEF prompt lacks frame identity. Actual cross-origin delegated geolocation iframe initially reported top-level origin; fix generic prompt attribution by dismissing when any subframe exists or appears before decision, no assumed frame identity. This gates new prompts; already remembered Chromium choices remain native policy, not a promise of preventing all delegated/background accesses. User-approved media additionally requires app Info.plist usage strings, real AVFoundation TCC authorized (request only if undecided, native completion main-queue with page/token/origin/visible checks, combined request all authorized); no OS bypass or fake device.

Current-origin `Page::sitePermissions($url)` resolves four native content settings through owning browser's RequestContext, `resetSitePermissions($url)` sets only their DEFAULT exact origin scope, cancels same-context/same-origin pending sibling requests (not other contexts); no arbitrary setting/ALLOW or wildcard, does not stop already active captures (close related tabs). Product page registers permission handler before load; background/hidden/stale tab/window dismiss, native dialog explicit Allow/Block/Cancel default Cancel, Privacy > Site Permissions… reads status and confirms reset, custom macOS camera/mic/location usage descriptions. Actual `smoke-permissions-restart` passed: no-handler denied, notification granted, location denied (no actual position), independent named initially prompt then dismiss/default and block, private not inherited, stale origin reset refused, reset exact scope, cross-origin delegated prompt conservatively dismissed after first observed attribution failure; late allow after navigation/close/sibling reset ignored. Repeated dismiss caused Chromium notification prompt suppression, preserve it; separate synthetic context for cancellation tests, no embargo bypass. Restart default geo denied/notify granted vs named geo prompt/notify denied, reset default prompt/prompt, named block kept, handlers 0/0 both. `php tests/profile_lifecycle_smoke.php ../myphp permissions` actual signed product scratch app passed both processes: hidden tab product handler dismissed without remembered change, explicit synthetic notification choices persisted, wrong-tab reset refused and actual product confirmed-reset boundary changes only target, private fresh policy, shutdown 0/0. No real location, notification delivery or physical device test; macOS backstage keychain unavailable unrelated to persisted permission choices. 799 framework/131 product checks, analysis, signed product package and extracted three usage descriptions, packaged private regression pass. Developer MacBook Air screenshot on `f545d546`/`9ac75a6` shows /media with “Microphone granted; tracks stopped”, confirming real microphone stream acquisition and immediate track stop. The developer subsequently confirmed both camera and microphone tests passed, including “Camera granted; tracks stopped”. Real media stream acquisition/stop is verified on macOS; detailed dialog/TCC sequence, location grant and notification delivery remain separate gates; loopback /media fixture is explicit manual button, stops tracks immediately, no upload. Full all-site permission list and auth/certificate workflows follow separately.

M1.21 — HTTP auth / strict certificates / file selection: reviewed Nook `d4cc502` [PageSession+Navigation.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/PageSession+Navigation.swift) challenge routing and [AuthenticationManager.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Nook/Managers/AuthenticationManager/AuthenticationManager.swift): no prompt for quiet/other-host resources; storage is profile-scoped, private never retained. Do not copy keychain persistence, proxy credential handling or local certificate exceptions. CEF pinned [login_delegate.cc](https://github.com/chromiumembedded/cef/blob/8900448/libcef/browser/net_service/login_delegate.cc) dispatches GetAuthCredentials on IO, AuthCallbackImpl posts continuation to its bound sequence. Native short mutex-protected single challenge slot per page, main-queue page ownership copied by value, exact main navigation origin/epoch/host/port, HTTPS or exact HTTP loopback, Basic/Digest only; deny proxies, other origins and schemes. Initial actual no-handler navigation opened Chrome's uncontrolled native login prompt and closing yielded SIGSEGV in Chromium/AppKit window teardown (synthetic .ips frames observed, exact stripped-symbol cause not proven). Fixed CEF documented [disable-chrome-login-prompt](https://github.com/chromiumembedded/cef/blob/8900448/libcef/common/cef_switches.cc) (delegates login to client, not auth/security bypass), production browser process only; no other runtime style/security changes. `Page::setAuthHandler` explicit opt-in, later app Fiber with canonical AuthRequest origin, AuthResponse sensitive fields, no credentials in event/log/catalog, cancel on navigate/stop/close/opt-out and discard stale tokens. Product visible selected window secure native Dialog::login, no app saved credentials; CEF may reuse its same-context session auth cache; no app password manager. Strict certificate on_certificate_error returns false; Chromium non-null setCertificateErrorHandler explicitly Unsupported, no exceptions or trust-store modifications; no client cert selection (continue without certificate), product cert error message. System backends unchanged.

File input: reviewed Nook [PageSession+UIDelegate.swift](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/Packages/NookWeb/Sources/NookWeb/PageSession+UIDelegate.swift) runOpenPanelWith (no agent page, window's panel, multiple/directories flags). Independently opt-in `Page::setFileSelectionHandler(fn(FileSelectionRequest $r) => ... selected files)`; native CEF on_file_dialog only OPEN/OPEN_MULTIPLE modes, main-only secure page (CEF no frame identity); ignore renderer title/default path, bounded literal extension hints/expanded list, no arbitrary filesystem/save/folder picker. One pending callback/token; navigation/stop/close/disable cancels, origin/frame rechecked before return. Trusted app returns explicit absolute regular user-selected files only, list/length/NUL/regular file/symlink/count checks native and PHP, cancel invalid. Product active visible selected window `Dialog::open` system picker, canonical origin, no default path, no concurrent auth/permissions/file prompt; no PHP bridge or filesystem disclosure beyond selected web file input. CEF enforces web activation; smoke-only fixed loopback fixture click symbol and helper absent from production; no general automation API. User-selected file may genuinely be uploaded by the website; no secret paths/logs. Folder upload, save mode and persistent file-system access remain unsupported.

Self-tests: smoke-auth real loopback Basic 401 without handler, correct grant, same-context cache, named retry after incorrect synthetic credential, private grant/fresh private 401, Digest grant, cancellation/cross-origin iframe no app callback, stale navigation and close answer rejected, handlers 0/0; after Chrome login routing correction no recurrence of initial crash. `smoke-certificates` newly generated self-signed TLS certificate without installing trust, actual -202 fail before auth, non-null exception handler refused, two passes incl final build; `smoke-http` real HTTPS/history/file-userinfo rejection passed. `smoke-upload` actual CEF user-input event and multipart POST with two generated text files verified bytes/count server-side, single/multiple grant, default deny/cancel/invalid directory/folder/stale/close, two passes, handlers 0/0. `php tests/profile_lifecycle_smoke.php ../myphp auth` actual signed scratch product, real BrowserState hidden-tab auth cancellation without dialog, explicit synthetic callback default grant/cache/new tab, named and private fresh 401, named grant, normal quit 0/0. 804 framework/131 product checks, analysis, final signed app 367.3 MB, nm confirms production host has no synthetic click symbol; persisted permission restart regression also passed. Physical secure login/open-panel clicks and real remote account/auth schemes, enterprise client certs and file folder upload remain separate—not qualified. No real credentials or files used; no need to repeat native transport tests on developer machine.

M2.1 — Spaces and Arc-style sidebar shell: developer explicitly requires UI 1:1 against Nook's current Arc-style reference, with independently implemented native MyPHP controls (no GPL code/branding/assets). Reviewed Nook `d4cc502` [dark screenshot](https://github.com/nook-browser/Nook/blob/d4cc502afab09205cb16d73313f9e6103530ef57/assets/screenshot-dark.png), NookDesign.swift sidebar inset 8, URL control 36, page inset 10/radius14, sidebar row/toolbar/footer, SidebarHistoryButtons.swift arrow.left/right/reload, SpaceSwitcherTitle.swift title/hover actions, SpacesList.swift and SidebarWidth.swift switcher (4pt gaps, 8..24pt items, compact dots below 22, horizontal overflow), TabsController+Intents/TabsController per-space selectedItemBySpace, dataStoreID/profile ownership. Preserve MyPHP desktop 220pt sidebar/HIG system metrics and natural material rather than faking Nook custom theme; layout placement matches reference (traffic-light-side navigation, address below, space heading, then tabs, bottom centered dock + add, no detail toolbar while sidebar is open). No fake favorites/pinned tiles yet; actual URL command palette, hover close, favorites/pinned/folders, custom themes/swipe and pixel comparison follow. Generic framework NavigationSplitView now honors desktop sidebar ListView::toolbar (toggle next to controls), safeAreaInset top/bottom while keeping native tagged row choice, tagged row contextMenu, and detail toolbarVisibility(hidden, for:navigationBar); default other apps unchanged. Product uses only those declarative APIs, address FocusState keyed as before, detail fallback toolbar when sidebar hidden, page inset/radius from reference, native symbol Space icons and hover heading actions, no external artwork.

Data: additive BrowserSpaceRecord table in existing profiles.store (no profile data migration), opaque ID/name/icon/position/selected/profileId, initial Personal with Default profile, one selected record, independent tab sets per space (immutable spaceId and profileId), visible tabs only active space; remembered selected live tab per space, Cmd+T/link inherits owner. Spaces menu plus bottom switcher create/switch/rename/icon/delete; choose existing named/default login context when creating, multiple spaces may intentionally share one profile. Selecting an unused profile creates its first named space; never silently move a page to another profile. Deleting space explicitly closes its tabs (active downloads guard), keeps profile data; at least one space, profile delete refused while referenced (also guard catalog result). Private window uses separate memory catalog, no persisted space. Selected space/name/icon/profile persist, tab URLs still session-only. Named context stays lazy until real navigation in Fiber, per-tab generation discards stale prep/close/Stop; restored named blank tab can safely navigate without startup keychain rush. Actual `php tests/profile_lifecycle_smoke.php ../myphp spaces` signed product passed twice: Personal/Research same Default 001111 separate tabs; Work initially 000000 then 001000, Work Research shares Work but separate tabs; actual native Spaces menu and new-tab owner, selected tab/draft follows, delete Research retains Default data, referenced Work delete refused; rename/icon/selected Work Research persists, next process has only one lazy blank then named navigation 001000, Default 001111, private fresh 000000, both normal shutdown 0/0. Packaged named/profile deletion (remove referencing space first), private, permissions, auth regressions passed. 762 framework/144 product checks (including additive M1 metadata migration and bottom-dock geometry), benchmark 30 frames and signed 367.4 MB product. Actual native screenshot attempted on Mac mini with isolated shell-only project (no CEF) twice, did not settle; control `examples/hello` also did not answer eval. No real screenshot/pixel parity asserted; developer macOS screenshot review required for UI target. No encrypted-cookie test repeated; earlier profile storage gates retained.

M2.1 visual follow-up: developer supplied side-by-side actual AGC and Nook window screenshots. Observed sidebar nav toolbar overflow (only Back and » instead of Back/Forward/Reload), full URL always editable with separate site settings icon versus compact host/path surface, space heading/dock selected styling. Reviewed Nook URLBarView.swift at `d4cc502`: separate host and faded path, head truncation preserving terminal host, non-default port retained, HTTP insecure mark, hover site settings, click-to-edit. Keep framework desktop 220pt native geometry (reference custom sidebar/theme differ), no fake favorites/folders before actual features. Fixed generic sidebar-owned toolbar reserve: toggle immediately follows system controls, compact internal toolbar padding 0/gap 2 with native 28pt controls; default toolbar unchanged. Added SwiftUI `truncationMode(TruncationMode::head|middle|tail)` for plain single-line Text measured candidates (tail existing unchanged) so long host retains suffix. Product idle address rounded 36pt capsule, semantic neutral fill, host/path separate, non-default port and insecure mark, hover settings button, clicked/Cmd+L restores full URL native FocusState, blank/new-tab paste unchanged; space title muted and current dock item neutral selected surface. 723 framework/148 product checks including simulated 78pt native controls reserve with all 3 nav buttons, head suffix and middle/tail actual painter strings, compact host/path/port/HTTP and click focus, benchmark 30 frames, real packaged Spaces/private lifecycle regressions and signed 367.4 MB. Initial developer screenshot compared; updated physical screenshot needed, no pixel parity claim. Favorites/pinned/folders, hover tab close, address suggestions/command palette and custom Space theme/resizable sidebar remain subsequent reference features.

M2.2a — Saved destinations and empty-space refinement: developer's updated side-by-side screenshot confirms all three navigation buttons fit and selected dock surface shown; remaining blank-state differences were a logical New Tab row, initially focused text field and centered placeholder text versus Nook empty space/idle URL surface/rounded empty page. Reviewed Nook `d4cc502` App/NookCommands.swift (New Tab opens palette, Cmd+D toggle pin from KeyboardShortcut.swift), NookTabsCore Model/TabTree Parent.favorites/pinned(spaceID), TabContextMenu.swift placement labels, PinnedGrid.swift max four columns, 48pt tile/minimum and 8pt gap, Pin original destination behavior. Product New Tab now creates an address draft only (new keyed FocusState even repeated Cmd+T), no tab/renderer until real URL submission, blank startup/switch idle; blur cancels unused draft, existing page stays visible while editing new URL (inline edit first; full command palette later). Native tagged sidebar now also renders Divider and untagged Button actions inside the same scrolled list without choosing a data row. Actual favorites grid above space heading (48pt/radius12, reference adaptive columns at standard 220pt width fits three, three visible rows then scroll to keep tabs reachable), persistent pinned rows above separator/New Tab/ordinary list, private explicit disclosure, regular blank rounded surface with no placeholder text. Real per-space destinations only, no fake tiles; native SF/favicon images, neutral selection, custom theme/width and drag/hover-folder later.

Data additive BrowserSavedRecord in profiles.store stable savedId/spaceId/kind/title/original URL/position/bounded PNG Blob. Pin to Space (Cmd+D toggle) / Add to Favorites in context menu moves actual live tab by savedId, no renderer duplicate; open saved focuses existing or lazy creates correct space/profile; close unloads live page keeps saved record, unpin/remove keeps live ordinary tab, move kinds retain saved identity. Saved original URL/icon not overwritten by live navigation (only exact saved document icon event), per-tab PNG attached to decoded image, persisted icons decoded after first frame, cache scoped profile; deleting space atomically deletes its saved entries but retains Profile. No saved catalog entries in private, no ordinary session restoration yet, folder hierarchy/drag reorder next. Actual packaged `php tests/profile_lifecycle_smoke.php ../myphp saved` passed twice: real two distinct CEF PNG icons, favorite/pinned metadata and exact original URL/icon through same-origin live navigation, Cmd+D handler, close/reopen new page without duplicate, two-process restore stored icon hashes/lazy decoding, Unpin retains live tab, Work saved item opens own context, both shutdown 0/0. Draft changes regressed actual packaged spaces/private/permissions/auth/named profile lifecycle all pass; headless tests verify empty/no renderer, draft paste/blur, actual grid/pinned row, migration/ownership/cascade; 766 framework/157 product checks, benchmark 30 frames and signed 367.4 MB package. Actual revised empty/favorite grid screenshot and physical drag/folder/command palette parity pending. User screenshot confirms top navigation correction only, not pixel parity. No real saved URLs/icons used in tests.

M2.2b — Address panel visual correction: developer's paired screenshots rejected inline editing; reference Nook `d4cc502` CommandPaletteView.swift, TabSuggestionItem.swift and URLBarView.swift show anchored search, 46pt-style action rows, selected accent row, current vs new tab submission and IME candidate priority. AGC now keeps the idle address control and overlays a 350pt panel at (8,40) (measured from the supplied screenshot), with plain focused field, real local live-tab matches, title/favicon/Space label, row highlight, arrows/Return, Escape and outside-click dismissal. Same-profile other-Space tabs are labeled and switch their owner; no other-profile or other-window suggestions and no remote typing requests. New Tab never creates a placeholder; typed submit retains current-vs-new intent. Stable outer overlay preserves page IDs and selection lifecycles. Browser-specific 236pt sidebar fits four 49pt tiles with 8pt gaps, stable columns even when partly filled, space heading without redundant dot; generic HIG width unchanged. App accent stays system-controlled pending Space themes.

Evidence: 172 product checks (panel crosses sidebar, focus/paste, row click, outside/Escape, keyboard selection, same-profile Space and foreign-profile refusal, four-column geometry); signed saved seed/restore real CEF pages and actual menu handler switch existing page, no duplicate, both shutdown 0/0. On the background Mac the normal screenshot automation timed out again; an isolated native GPU window fixture with synthetic live-tab metadata, direct last-frame capture, showed the actual 350pt panel and three rows. Selected fallback icon contrast fixed and re-captured. This capture excludes system traffic lights/physical input and does not prove CEF compositing in a foreground window. Full command palette/history/remote suggestions, Space theme, resizable sidebar, folders/drag and physical screenshots remain pending. Framework Input::textKey now leaves app key handlers to the native IME while marked text exists (both ordinary TextState and custom client); focused regression demonstrates native marked-state candidate priority.

M2.2b typography follow-up — Developer side-by-side at 2× rejected the search glyph and inconsistent text sizes. Checked Nook v1.7.0 `d4cc502` NookDesign.Font/Size, URLBarView, CommandPaletteView and TabSuggestionItem; tagged v1.0.4 MiniCommandPaletteView shows the compact anchored variant and 24pt icon chips, 14pt favicons, 13pt title and 12pt action roles. Current tagged source uses a different palette from the supplied screenshot (wide centered/neutral, no Contact the Team); exact installed version still unknown. Target the supplied image: 350pt panel, 9pt inset, 34pt header + 8pt result gap, 46pt rows/4pt gaps, 13pt medium field/action and semibold titles, 12pt regular magnifyingglass, 13pt semibold arrow. Search-help info button has real explanatory dialog; no fake contact destination. System theme remains unchanged.

Framework root causes: explicit ImageView fonts were multiplied by 1.2 and forced into a square; native explicit symbols now honor the actual point size/weight, aspect and backing scale. Editable text previously flattened Medium to Regular and Semibold to Bold; preserve exact weight in simple shaping style bits while retaining legacy 400/700 cache keys, translate Android JNI weight ABI, Pango/DirectWrite and CoreText. Load AppKit/UIKit before the first CTFont to avoid late-bridging exception (observed in standalone probe); release original when creating trait copy. Measured native 13pt prompt 137.18pt Medium, 152.40pt for former 14pt Bold. Old default 15.6pt magnifier ink 28×34px; 12pt regular native 2× ink 26×23px. Actual direct native GPU capture of synthetic three-tab fixture at 2×: prompt ~274px, glyph ~26px, first row y=102px from panel top (reference ~272,24,103 respectively); no system traffic lights in GPU capture. 567 framework checks (Windows native checks skipped on Mac), 174 product, signed CEF saved regression 0/0, 30-frame benchmark. User foreground acceptance and matching installed Nook version, Space theme/hover/animations still pending. No cross-platform GUI claim.

M2.2b reference correction — Developer clarified the earlier comparison screenshots were Arc, not Nook, and explicitly chose current Nook source as the primary baseline. Re-read Nook v1.7.0 `d4cc502` NookCommands.swift, CommandPalette.swift/View, TabSuggestionItem/GenericSuggestionItem, URLBarView, NookDesign Font/Surface/Radius/Spacing, SidebarWidth, PinnedGrid and SpaceView.newTabButton. Replaced Arc-derived 350pt shared panel with distinct global and clicked-address presentations: Cmd+T/New Tab and Cmd+L/Open Command Bar use centered 765pt width (window width minus 20 below 785), 328pt placement region, radius24, raised semantic surface, heading 17pt semibold, 13pt regular symbol, neutral .08 selected/.045 hover, 46pt rows/5pt gaps, 13pt semibold title and 12pt medium action; typed URL/search row has no tab action. Cmd+L prefill replaces current destination; Cmd+T creates only after submit, leads with matching open-tab prefix as reference. Clicked URL expands 440pt (window minus32), radius15, 50pt header, 12pt medium input, 16pt search symbol, 45pt rows/20pt icon/11pt host, only current Space initial suggestions. Both select initial URL on fresh keyed field (MyPHP TextField::selectAllOnAppear convenience), preserve caret on rebuilt frames, IME priority and no background native duplicate. No fake Arc info/contact row. Browser-specific standard sidebar260 with adaptive four 55×48pt favorites, 8pt gaps/inset, page inset8/radius14, 36pt New Tab/2pt vertical inset and real shortcut hover. Framework default desktop width unchanged.

Evidence: 442 framework checks incl generated API/usage/install, 180 product headless checks (centered/narrow/anchored dimensions, weights, prefill selection, keyboard, cross-space/profile guard), 30-frame benchmark, actual signed saved CEF phases both0/0 with Cmd+L command menu prefill and Cmd+T live reuse. Native GPU 2× synthetic captures of both distinct panels, no system lights/physical input. Current source baseline now resolved; full actual foreground Nook comparison, recent ordering, history/remote search/autocomplete/site search/lookup, theme, resize/drag/folders remain separate. Semantic surfaces and native system control defaults retained; no claim of complete visual parity.

M2.2c1 — Space themes and adjustable sidebar. Reviewed Nook v1.7.0 `d4cc502` SpaceTheme/SpaceThemeEditor/ThemeCanvas (normalized puck, derived analogous/complementary hues, OKLCH intensity/inactive dimming, tile colors, 300pt panel/canvas, dot pitch7, key40/companion28/ring4, grab offset, bottom14pt controls), SidebarWidth/SidebarDrag/SidebarResizeView (standard260/min164/max500/hide82/snap14/leave speed50, 8pt seam handle/inset10, double-click reset, hide retains start width). Independent PHP BrowserTheme uses standard OKLab/sRGB gamut reduction, real 1–3 color puck canvas, nine working swatches, intensity/reset; custom chrome fills sidebar and page gutters, favorite/dock colors follow Space. Draft previews live, persists on gesture end/buttons/editor close, not repeated writes during drag. Additive Space fields, singleton BrowserPreferences regular width outside CEF; private memory defaults/no persistent theme. Pointer resize supports clamp/snap/velocity/hide/reset, native cursor. Framework explicit NavigationSplitView color/gradient spans both columns without default opaque fills; existing native defaults unchanged. View::pointerStyle uses system cursor bridge.

Evidence: 785 framework, 203 product headless (actual press/drag/release/seam/double/snap/max/hide, puck/companion/wheel/swatches/intensity, store reopen/isolation and previous schema migration), benchmark and generated API; signed Spaces two-process distinct themes/340 width and default/named/private isolation, saved CEF regression both 0/0. Native synthetic GPU 2× capture shows wider sidebar and three-color editor/gradient; no physical pointer or foreground CEF screenshot claim. Nook preset pages/tone, per-Space forced appearance (system controls retain native appearance), texture/noise dial and snap haptics still pending; no fake controls. Developer requested agent-owned UI verification, no repeated developer screenshot requests.

M2.2c2 — Theme presets and noise. Reviewed Nook v1.7.0 ThemeSwatches/ThemePresets, NoiseKnob/ScrollCatcher, FilmGrain, SpaceChromeBackground and SpaceTheme: three pages of nine22pt swatches/20pt arrows, grayscale tone distinct from zero saturation, 56pt texture dial with click-to-cycle and ±135° drag, four periodic textures at backing-pixel scale, opacity grain×.4, discard pass when zero; companion gradients diagonal. Product reference pastel/muted palette converted from P3 to sRGB swatches, independent OKLab forward/inverse, tone cleared on puck movement, additive tone/grain/texture fields persisted on drag completion; 27 real colors and gray tone, dial click/drag. BrowserThemeTexture independently generates four wrapped deterministic premultiplied-alpha tiles (256/192/300/128px, grain/local blur/diagonal/twill), cached once; first construction measured7/10/25/2ms, not per-frame. MyPHP ImageView::resizable(resizingMode: ImageResizingMode::tile) repeats bitmap at window backing scale, clips partial tiles via atlas UVs. Stable background wrapper, explicit clear split surface only for custom theme, noise behind controls, no forced system appearance.

Evidence: 812 framework, 218 product (actual paging/gray/texture tap/rotation/zero-pass/4 distinct cached tiles/reopen/legacy migration, tiling9quads/partial edge), benchmark and generated API; signed Spaces two-process restored denim/tweed/gray tone/strength and named/default/private isolation, 0/0. Native 2× GPU fixture capture shows actual dial and denim chrome (not physical input or foreground CEF image). Remaining: exact P3 colors, preset previews, per-Space appearance scope without forcing native controls, noise wheel/adjustable accessibility and snap haptics, foreground comparison; no fake controls. Next tab hover close and saved states.

M2.2d — Tab hover controls and saved lifecycle. Reviewed Nook v1.7.0 `d4cc502` NookUI/Rows/SpaceTab.swift, PinnedTabView.swift, NookDesign.Tab/Size, TabsController.hasLeftHome/resetToHome/unload and TabContextMenu. Source: 36pt row/13pt medium title/16pt icon/radius12, 20pt trailing button/12pt medium SF symbol, hover X ordinary, synced loaded minus unload, unloaded X remove; .55 unloaded content, 20pt favorite icon, 14pt hover return-home corner and neutral/themed hover/selected fills. Independent product uses saved identity keyed apart from selection tag, loaded or pending live logical tab vs durable record, live title/favicon shown while open (no cross-origin saved fallback), origin+normalized path drift (query/fragment and trailing slash ignored; unlike Nook different scheme/port is treated as different home), Reset to Pinned URL navigates same owned CEF page, minus goes through existing close/download/ack ownership, X on unloaded removes metadata, unpin keeps live ordinary tab. Favorites get actual unloaded/loaded shade/reset affordance without selecting tile. Framework tagged Label/Text rows support sidebarTrailing(fn(bool hovered)=>View|...), explicit id separate from tag, row font/height/radius/content opacity; child button consumes click before parent selection. Real GPU screenshot exposed rich single-line weighted text spilling past pill: Layout width-limits rich single-line to one line with ellipsis and Painter clips excess; divider padded face corrected with 1pt frame. No default native row style changes for unmodified apps.

Evidence: 813 framework checks and 230 product (actual pointer hover/click nonselected row, minus retains saved item/selection, stable id after unload, X deletes only unloaded record, drift/reset affordance, overlay button distinct from tile, medium rich ellipsis), generated API and 30-frame bench. Actual signed saved lifecycle: navigate off home, reset same CEF tab without duplicate and original title/PNG/URL unchanged, unload/reopen new page and unloaded removal; saved and Spaces (theme/profile/private) two-process 0/0. Native synthetic 2× GPU capture confirmed loaded/unloaded contrast and corrected title ellipsis/divider; background Mac did not reliably redraw on synthetic hover, physical hover not claimed (headless hit routing verified). No repeated developer screenshot requests. Rename/audio/multiselect/close animation/favorite glow and nested folders/drag remain separate.

M2.3 — Persistent nested folders and drag reordering. Reviewed Nook v1.7.0 `d4cc502` NookTabsCore TabTree/TabTree+Changes (maxFolderDepth 5, cycle/depth validation, folders-first alphabetize, subtree delete), TabFolderView/FolderContextMenu (20pt desktop indent per depth, open/closed folder icon tinted by Space accent, child count, hover ellipsis menu, Rename/Add Tab/New Folder/New Folder Inside/Alphabetize/Collapse All/Expand All/Delete) and SpaceView drag zones. Additive BrowserSavedRecord fields (`parentId`, `open`, `kind='folder'`) persist folder hierarchy and expanded state in `profiles.store`; Favorites remain flat (`parentId=null`). BrowserSavedItems enforces max depth 5, rejects cycles and cross-space parents, flattens the pinned outline in display order, and atomically deletes folder subtrees while BrowserState closes any live CEF tabs inside deleted folders. Sidebar rows support pointer drag reordering across favorites, ordinary tabs, and pinned items/folders (dropping over a folder moves the item inside and expands it). Framework: NavigationSplitView tagged rows now forward leading padding, borders and DragGesture without breaking native selection, and build sidebar content once per frame; Runtime::draggableAround and View::dragGesture preserve full press-origin translation when a DragGesture on a Button wrapper promotes from a child press.

Evidence: 845 framework checks (including nested sidebar row indentation, DragGesture without selecting row, and promoted Button DragGesture keeping full translation without click), 248 product headless checks (5-level nesting, 6th-level and cycle rejection with error reporting, alphabetize folders-first, 20pt indent, click collapse/expand preserving active tab, pointer drag reorder of ordinary tabs and favorites, drag-into-folder, disk reload persistence, subtree delete closing live tabs), 30-frame benchmark, and generated API reference current. Real signed CEF `saved` and `spaces` two-process regressions passed 0/0: nested folders and pinned item survive restart, lazy reopen inside nested folder works, deleting folder closes its live CEF tab cleanly. Native 2× GPU fixture capture verified indented nested folders, theme-tinted icons, child counts, and loaded/unloaded opacity. Live drop-line animation, inline folder rename, multi-selection drag and cross-section drag remain subsequent.

M2.4 — Lazy tab session persistence, Reopen Closed Tab and Space/chrome shortcuts. Reviewed Nook v1.7.0 `d4cc502` DeviceState.swift (`closedLimit = 50`, per-space selection), NookCommands.swift and KeyboardShortcut.swift (`Cmd+Shift+T` Reopen Closed Tab, `Cmd+Shift+C` Copy Current URL, `Cmd+S` Toggle Sidebar, `Cmd+Opt+Right/Left` Next/Previous Space, `Ctrl+1..9` Go to Space). Added additive `BrowserSessionRecord` and `BrowserSessionTabs` in `profiles.store` storing regular-window ordinary tabs (`tabKey`, `spaceId`, `url`, `title`, `position`, `selected`). On startup, ordinary tabs across Spaces restore lazily (`showWeb=false`, `loading=false`, dimmed 0.55 in sidebar, zero CEF renderers created upfront); `ensureActiveLoaded()` lazily creates the CEF renderer for the active Space's selected tab on `readyToShow`, and other restored tabs load only when selected. Deleting a Space removes its persisted session tabs in the same transaction; Private windows never read or write session tabs. Both regular and private windows keep an in-memory closed-tab stack (capped at 50, cleared on window close) with `Reopen Closed Tab` (`Cmd+Shift+T`), plus `Copy Current URL` (`Cmd+Shift+C`), `Toggle Sidebar` (`Cmd+S`), `Next/Previous Space` (`Cmd+Opt+Right/Left`) and `Ctrl+1..9`.

Evidence: 267 product headless checks (disk reload lazy restore across Spaces, zero upfront renderers, per-Space selection, Next/Previous Space wrap, closed-tab stack, Toggle Sidebar, menu accelerators, private isolation) and 30 PHP files static analysis clean. Real signed CEF two-process regressions (`spaces`, `saved`, `private`) all passed 0/0: 4 ordinary tabs across 3 Spaces restored lazily, active tab lazily loaded in Work profile, Reopen Closed Tab menu restored a live CEF page, Personal/Work tabs lazily loaded with isolated profile storage, Private window started empty. Swipe Space gestures, sidebar auto-hide, history/autocomplete and Settings remain subsequent.

M2.5 — Per-profile local browsing history, History sheet (Cmd+Y) and Command Palette history matching. Reviewed Nook v1.7.0 `d4cc502` SearchManager.swift (title-first then visit-count then recency ranking), HistorySuggestionItem.swift (clock/host row without Switch-to-Tab pill), HistoryPageView.swift (searchable history with Cmd+Y) and NookCommands.swift (Clear Browsing History). Added additive `BrowserHistoryRecord` and `BrowserHistory` in `profiles.store` strictly scoped by `profileId` (capped at 2000 entries per profile, oldest pruned). Real CEF document commits record visits and page title updates update titles; Private windows never record or query history. Command Palette and clicked address panel include deduplicated local history matches for the active profile only; selecting a history suggestion navigates in-place or opens a new tab per the current draft mode. Added `View > History…` (`CmdOrCtrl+Y`) searchable sheet (open entry, delete individual entry, Clear History for active profile) and `Privacy > Clear Browsing History…`. Named profile reset/delete clears that profile's history while preserving other profiles.

Evidence: 276 product headless checks (command palette history ranking/matching, cross-profile isolation, History sheet search & individual delete, disk reload visit count persistence, clear active profile preserving others, Cmd+Y shortcut, Private isolation) and 32 PHP files static analysis clean. Real signed CEF `spaces` (two-process) and `named` (three-process reset/delete) regressions both passed 0/0: real CEF visits persisted isolated history per profile across restart, Private visits never leaked into Default or Work history. Remote search suggestions, inline host autofill, full-text page indexing and Settings remain subsequent.

M2.6 — Settings center (Cmd+,), configurable search engine and persistent download history. Reviewed Nook v1.7.0 `d4cc502` Settings/General.swift (`Picker` for default search engine, startup session restore toggle) and SearchUtils.swift (`normalizeURL` with template substitution). Extended `BrowserPreferences` additively with `searchEngine` (Google, DuckDuckGo, Bing, Kagi, Baidu) and `restoreSession` (default true), persisted outside Chromium storage so profile resets keep app preferences. `NavigationInput::resolve` now substitutes `{q}` in the configured template while keeping strict local URL validation. Added `BrowserDownloadRecord` and `BrowserDownloadHistory` (bounded at 200 entries) recording terminal regular-window downloads once; Private windows never record or expose persistent download history. Added finite-height desktop Settings sheet (`View > Settings…`, `CmdOrCtrl+,`) with search engine picker, session restore toggle, sidebar width display/reset and history/download cleanup controls; `CmdOrCtrl+Shift+J` shows active downloads above persisted past downloads on the Library's Downloads page, with reveal and Move to Trash; Clear Download History is in the menu and in Settings.

Evidence: 286 product headless checks (DuckDuckGo/Kagi templates, explicit URL guard, Settings sheet rendering, Cmd+, shortcut, search engine & restoreSession=false persistence skipping session restore, terminal download deduplication & disk reload, clear download history, Private isolation) and 34 PHP files static analysis clean. Real signed CEF `spaces` two-process regression passed 0/0. Custom search engine editor, site search shortcuts and M3 performance/hibernation/packaging optimization remain subsequent.

M3.1 — Background tab hibernation and manual tab unloading. Reviewed Nook v1.7.0 `d4cc502` TabsController+Intents.swift (`unload`, `unloadAllHidden`, protecting active/busy tabs). Added `BrowserState::unloadTab()`, `unloadInactiveTabs()` and `hibernateIdleTabs()` with per-tab monotonic last-active timestamps (`tabLastActive`). Unloading cleanly destroys the tab's CEF WebView (releasing its renderer process) while preserving the tab row, title, URL, favicon and saved identity dimmed at 0.55 opacity; re-selecting or reloading lazily recreates the CEF view. Tabs with active downloads are protected from unloading. Added `View > Unload Inactive Tabs`, per-tab `Unload Tab` context menu action, persistent `idleUnloadMinutes` preference (Never / 15m / 30m / 1h / 2h, default 30m) in Settings, and a 60s periodic hibernation check in `BrowserApplication`.

Evidence: 290 product headless checks (idle hibernation threshold, active-tab protection, active-download protection, idleUnloadMinutes persistence) and 34 PHP files static analysis clean. Real signed CEF `spaces` two-process regression passed 0/0: multiple live CEF views reduced to 1 via real `Unload Inactive Tabs` menu dispatch, re-selecting Personal lazily recreated its CEF view with preserved Default profile storage. Memory/CPU profiling, bundle size reduction, delta updates and M4 Windows/Linux Chromium remain subsequent.

M3.2 — macOS Chromium bundle locale pruning (`chromiumLocales`). Audited the 367.4 MB `AGC Browser.app` bundle: 51 MB of the 89 MB CEF `Resources/` directory consisted of 220 `.lproj` locale packs, whereas `en`, `en_GB`, `zh_CN`, `zh_TW` total 2.3 MB. Added optional `chromiumLocales` (`list<string>`) in `myphp.json` and `CefSdk::pruneLocales()` invoked in `CefSdk::stageBundle()` before codesigning; omitting `chromiumLocales` keeps all locales unchanged, invalid locale codes are rejected, and `en` is always retained as Chromium's fallback. Configured `AGC Browser` with `["en", "en_GB", "zh_CN", "zh_TW"]`.

Evidence: 392 framework checks (`build` 279 + `cef_sdk` 113 including `CefSdk::pruneLocales` retention and invalid-code rejection). Actual macOS arm64 signed `AGC Browser.app` shrank from 367.4 MB to 319.4 MB (-48.0 MB / -13.1%) with `codesign --verify --deep --strict` passing; real signed CEF `spaces` two-process lifecycle smoke built with pruned locales (319.4 MB) passed 0/0. Further binary/resource stripping, delta updates and M4 Windows/Linux Chromium remain subsequent.

M3.3 — In-app native updater and Arc-style UpdateCapsule integration. Wired MyPHP's native Ed25519 + bsdiff updater plugin (`MyPHP\Plugins\Updater\Native\Native::plugin()`) in `app.php`; development builds never check in the background. `BrowserState` subscribes to `Updater::onChange()` (unsubscribing on `windowClosed()`) and exposes `checkForUpdates()` via `Help > Check for Updates…` and the Settings sheet. When a real newer version is reported by the updater in a regular window, `UpdateCapsule` appears in the sidebar `bottomAccessory` above the Space dock (hidden when no update is available; never shown in Private windows). No fake feed URL or signing key is embedded; production Ed25519 key, HTTPS feed, Developer ID signing and notarization remain release gates.

Evidence: 293 product headless checks (Check for Updates menu item, UpdateCapsule hidden when empty and rendered when an update version is available), 34 PHP files static analysis clean, and signed macOS arm64 `AGC Browser.app` (319.5 MB) passed `codesign --verify --deep --strict`. End-to-end signed bsdiff delta update against a live HTTPS feed and M4 Windows/Linux Chromium remain subsequent.

M2.7 — Inline tab/folder renaming, cross-section sidebar drag, and horizontal trackpad Space swiping. Reviewed Nook v1.7.0 `d4cc502` SpaceTab.swift, TabFolderView.swift (`SidebarRenameState`, custom tab title overriding live page title + Reset Tab Name, inline TextField commit on Enter/blur and cancel on Escape), SpaceView drag sections, and SidebarSpacePager horizontal swipe. Added `View::onScrollWheel(fn(float $dx, float $dy, bool $precise, bool $momentum): bool)` in MyPHP (forwarding scroll events to `NavigationSplitView`'s sidebar column while leaving vertical scrolling and native tagged selection intact) and allowed inline `TextField`/`Stack` rows in native tagged sidebars. AGC Browser now supports inline renaming of folders, pinned tabs and ordinary tabs (`Rename` / `Rename Folder` / `Reset Tab Name`), cross-section dragging (ordinary tab dragged upward into pinned/folder, pinned dragged upward to Favorites or downward to unpin, favorite dragged downward to Pinned), and axis-locked horizontal trackpad swipe over the sidebar to switch Spaces with a 0.35s cooldown.

Evidence: 320 framework checks (including `onScrollWheel` horizontal wheel delivery on `NavigationSplitView` sidebar), 305 product headless checks (inline folder rename, custom tab name surviving title updates + reset, all four cross-section drag paths, axis-locked horizontal Space swipe + cooldown + vertical scroll passthrough), 30-frame benchmark, generated API reference current, and real signed CEF `spaces` & `saved` two-process regressions 0/0.

M2.8 — First-launch 4-stage Onboarding and real Arc/Safari/Dia data migration. Reviewed Nook v1.7.0 `d4cc502` OnboardingView.swift, HelloStage.swift, ImportStage.swift, StageIndicator.swift, StageFooter.swift, NookDesign.Surface.onboardingBackdrop, and ImportManager ({Arc,Dia,Safari}.swift). Implemented AGC Browser's own 4-stage full-window onboarding on first launch (`BrowserPreferences::onboardingCompleted`, skipped for private windows and automated fixtures, re-openable via `File > Import Browser Data…` and `Help > Welcome to AGC Browser…`): forest-green gradient + subtle grain texture, 4-dot stage indicator, Stage 0 welcome (`Say Hi to AGC Browser`), Stage 1 browser selector (`Arc`, `Safari`, `Dia`), Stage 2 default search engine picker with import summary, and Stage 3 completion (`All done` / `Start browsing`). Implemented `BrowserImporter` independently in PHP: parses Arc `StorableSidebar.json` + `User Data/Local State` (Spaces, named Profiles, Favorites, nested Folders + Pinned Tabs, lazy Unpinned Tabs), Safari export folders (`Bookmarks.html` nested folders + `History.json` visits, via explicit user `Dialog::open`), and Dia `StorableProfileContainers.json` (Favorites + Window tabs). All imported URLs pass `NavigationInput::url()` (rejecting `javascript:`, `file:`, credentials); cookies, passwords and Keychain secrets are never read.

Evidence: 316 product headless checks (4-stage onboarding UI, persistence across reload, synthetic Arc/Safari/Dia import fixtures with unsafe URL rejection and menu item registration), 35 PHP files static analysis clean, and native 2× GPU capture verifying the forest-green + grain backdrop, 4-dot indicator, app emblem and white pill CTA button. Physical foreground onboarding/import test on MacBook Air pending.

Reliability side task: debug preview explicitly starts MyPHP CrashReporter
before App::run/CEF, local only. Per-process locked marker, PHP exception/fatal
and next-launch matching macOS .ips sanitized frame projection, bounded
private queue. AGC Server reuses existing authenticated crash admin with
private dedicated disabled-by-default ingestion. No upload without explicit
consent and runtime token. 397 framework/105 product, server SQLite 4/39,
signed app metadata pass; actual native crash recovery/HTTPS upload pending.
User approved separate public share path. Debug preview configures existing
AGC crash-report endpoint for manual sharing only, Help menu confirmation
explains fields and link access, then HTTPS `shareLatest`, clipboard link
(no auto public upload). Framework retains one latest sanitized report after
private ACK, discard clears. Server strict idempotent shared copy only
accessible by exact link, not public list/groups; private admin detail remains.
406/105 checks, server 4/52/signature pass; real HTTPS/dialog pending.
Update both repos, not the old released SDK.

Command Palette state (AGC-112) — re-read Nook v1.7.0 `d4cc502`
CommandPalette.swift, CommandPaletteView.swift, URLBarView.swift and
NookCommands.swift. The palette is its own per-window state,
`CommandPaletteState` (isVisible, prefilledText, shouldNavigateCurrentTab;
open/openWithCurrentURL/close/toggle, open setting isVisible on the next turn
of the loop as Nook does). Its field takes the focus when it shows and losing
the focus does not close it; Escape, the dismiss layer, a chosen row and picking
a page close it. The sidebar's address editor keeps `addressFocused`: it is
cancelled on focus loss, a Space change and when the palette opens, as Nook's
URLBarView. Earlier both shared `addressFocused` plus an `addressPalette` flag,
so the palette showed whenever that field took the focus and stayed up while a
menu command left the focus where it was. One difference from Nook stays on
purpose: the sidebar is outside the dismiss layer so its rows take the click
(AGC-76), and picking a page closes the palette. Extensions > Chrome Web Store
loads in the selected page, not a new tab; a window with no page selected (Nook
always has one) opens it in a new page instead of doing nothing (AGC-113).
Launch and Dock reopen follow Arc at the developer's request (AGC-125, replacing
AGC-115's Nook flow): `startLikeArc()` selects no page and opens the palette, whose
open tabs, with an empty query, list the last used first (the session keeps the
order as `BrowserSessionRecord::$recent`), and every Space's folders, pinned and
ordinary, start collapsed. A private window opens empty.

Quit dialog (AGC-116) — Nook v1.7.0 DialogManager.swift, DialogView.swift and
BrowserManager.showQuitDialog. The window's `DialogState` (isVisible,
activeDialog, closesOnBackdropClick; showDialog/closeDialog, the dialog kept
0.25s to fade) is drawn by `BrowserDialogView` over all else: the 0.4 black
scrim closing it, a StandardDialog card (500pt at most, 16pt inside and corner,
raised surface, hairline, floating shadow), DialogFooter and DialogButtonStyle
(primary the Space's accent, its text a 4.5:1 shade of it). ⌘Q is an item of its
own, as Nook replaces .appTermination; AppKit's terminate: would skip the dialog.
With Warn before quitting on it shows the dialog, Always Quit turns the warning
off and quits; off, it quits. The Dock's Quit passes only the downloads check,
Nook's applicationShouldTerminate. Escape and Return are taken window-wide while
the dialog shows; as it shows the keyboard leaves the page and fields for it
(Nook's makeFirstResponder(nil)). The earlier hold-⌘Q HUD, from Chrome and Arc,
is gone.

The quit dialog's look and texts are Arc's (AGC-117), on Nook's DialogState
and host: a 449pt card, 27pt inside, 20pt corners, dark with a touch of the
Space's accent; the app's icon and "Quit AGC Browser?"; "Quit, and don’t ask
again" on the left, "Cancel" with an ESC keycap and "Quit" with a Return keycap
on the right, 36pt high, the accent filling Quit. As in Arc, a second ⌘Q while
the dialog shows quits, and so does ⌘Q held 0.65s (`quitIfKeyHeld`, MyPHP's
`Runtime::isQuitKeyHeld`). A held ⌘Q acts once (AGC-118) and, as
Chrome's, closes the windows at once but quits only when it is let go (AGC-119):
an app quitting while the key repeats beeped, Arc too. With downloads running it
quits at once, so that mayQuit() shows them. The Quit item does not repeat
(MyPHP's `MenuItem` `repeats: false`, AGC-120): held, the key's repeats are taken
before the menu bar, which no longer flashes, as Chrome's. Its buttons press as
Nook's DialogButtonStyle (0.95 scale, 0.8 opacity, NookDesign.Motion.quick) with
MyPHP's `buttonStyle(Closure)` (AGC-121); Return reaches the dialog's shortcut
though the card has the focus (MyPHP leaves Enter at a view focused() gave the
focus to, nothing to press, to the window's shortcuts).

Session history (AGC-123): each ordinary tab keeps its back list across a
restart. As a page commits, MyPHP's `Page::navigationHistory()` reads Chromium's
list; the session record keeps the page and up to 30 entries before it
(`BrowserSessionRecord::$history`). Restored, the tab's first load goes through
`Page::restoreNavigationHistory()`, which puts the entries back as small data:
documents standing for them and then loads the page, so Back, Forward and the
swipe are Chromium's own; a document reached by Back loads its page in its place.
Forward entries are not kept: Chromium goes forward only to pages it showed.
A Favorite or pinned page keeps the page it last showed and its back list the
same way (`BrowserSavedRecord::$history`, Nook's DeviceState.openPages) and
reopens there.

Background tab loading (AGC-124), Chrome's TabLoader: the session keeps the
Favorite and pinned pages open at quit (`BrowserSessionRecord::$savedId`) as well
as the ordinary tabs. Once the window shows its page, `startBackgroundLoads()`
loads the other restored tabs one after another, Favorite and pinned pages first;
each starts when the one before finished, failed or took 10 seconds. Memory
pressure (MyPHP's `App::onMemoryPressure`) stops it; the tabs left load as chosen.

Startup warming (AGC-125) replaces that order with Nook's StartupLoadMode
(BrowserManager.applyStartupLoadMode): Settings › On Startup picks Last Tab Only,
Last Tab & Favorites, or Last Tab, Favorites & Space (default). The last used tab
warms first, then the open Favorite and pinned pages, then the current Space's
tabs; each waits for the one before to finish, 0.35 s apart, and a page taking
over 10 s stops the warming, as Nook's values. Memory pressure in the last 60 s
stops it too. Two differences from Nook: Favorites are warmed as Nook's setting
descriptions say, though its code warms only the Space's tabs; and Low Power
Mode is not checked, since MyPHP has no API for it.

Multiple regular windows (AGC-128), Nook's TabsController and BrowserWindowState:
the regular windows share one tree of tabs. File › New Window (⌘N,
`BrowserApplication::newWindow()`) opens a `BrowserState` beside the last used
one (`sibling:`). Its `BrowserTabs` shares the items and the numbering, and its
`BrowserSpaces` (`forWindow()`) shares the spaces. The tabs' pages and what is
kept per tab (`BrowserState::SHARED`) are bound by reference to the other
window's. The selection, the space shown, the split, the palette and the dialogs
stay the window's own. Only one space is saved as active, the one a window
chose last. A tab's page reports to the window it is in (`BrowserPageOwner`).
Page ownership (AGC-129) is Nook's TabsController.pageOwnerWindow: the
latest window to choose a tab holds its live page (`takeControl`). Choosing
moves the page there as it is (MyPHP's `WebView::moveTo`). Another window still
showing the tab shows Nook's PageElsewhereView ("Open in another window",
Move Here, Go to Window), in the page or a split pane. A window about to close
(its `close` listener, `windowClosing()`) hands the pages another window shows
to that window before it destroys its pages; when quitting, none moves. The
placeholder uses `Color::secondary` at 0.6 where Nook's uses `.tertiary`, and
regular-size buttons where Nook's are large: MyPHP has no hierarchical
tertiary style or `controlSize` yet. A change to the
tabs or spaces prunes the other windows' choices (`siblingTabsChanged`).
Closing a window keeps its tabs for the others: the pages it held that no
other window shows unload, and load again where chosen, with their back lists. Hibernation leaves alone a tab
any window shows. A new window opens on no page with the palette open, as
Arc's. Only the first window restores the session and warms tabs.

Saved windows (AGC-131) are Nook's DeviceState.windows. Each regular window has
a `BrowserWindowRecord`: the space it shows, the tab it shows in each space,
its split, and its frame. Tabs are named by their session keys. The records are
kept in `BrowserSessionWindows`. A window mirrors its record as it changes
(`persistSession`, and half a second after it moves or resizes); in full screen
it keeps the last frame. A window opening takes the first record no open
window has (`claimWindowRecord`). A window closed while others stay drops its
record; quitting, every record stays. At launch the first window takes the
first record, then `restoreWindows()` opens one window per record left, each as
it was, and the first comes back to the front with Arc's launch. With session
restore off a window keeps its frame but not its tabs, and the extra records
are forgotten. A Dock reopen takes the last window's record.

A tab dragged from the sidebar over the page splits it (AGC-143), as Nook's
SplitDropCaptureView and SplitPreviewOverlay. The sidebar's drag is MyPHP's
own gesture, so the pointer stays with it over the web view: the drag state
(`splitOver`) sees it past the sidebar, inside the page rect the window's
overlay records, and shows two cards (`BrowserSplitPreviewOverlay`). A drop
on a card calls `enterSplit` for that side: beside the chosen page, or in
place of that pane when a split is open. Anywhere else on the page a drop
does nothing. Open tabs and pinned tabs (in folders too) take part, as
Nook's tabs of them; a pinned one with no page yet opens it in the
background first (`savedTabOpened`). A Favorite stays as it is, as Arc's: a
copy of its tab, at the page it shows with its back list, takes the side
(`favoriteCopy`, AGC-159). Folders do not.

The split pair is one sidebar row (`splitAnchorId`, Nook's SpaceView.splitPair:
of all the rows drawn, pinned, in folders or open, at the left tab's row, or
the right's when the left has none, as a Favorite or in a closed folder;
AGC-157). Each half is its tab's drag source (AGC-155, Nook's SplitHalfTab),
a pinned tab's dragging as its pinned row, dropping as any tab does; the
pair stays. Drops are measured over the rows drawn (`shownPinnedOutline`,
`shownOrdinaryOutline`) and committed to the whole outline, so a drop below
the pair lands below both of its tabs.

A split pane's toolbar takes the color along its page's top edge as drawn,
as Arc's (AGC-158; measured: Arc's bar is the page's top color even on a
site with no `theme-color`): MyPHP's `topColorChanged`, read from the drawn
page every second, is kept on the tab as `topColor`; on it the icons and text
are white, or black on a light color (MyPHP Theme's text on the accent).
Only the split's panes listen to it (`syncTopColor`, run by the setters of
`splitLeftId` / `splitRightId` and as a pane's page is made): reading it
keeps Chromium drawing the page, which with every tab listening cost 42% of
a core idle with five tabs (AGC-164).

A page whose process ended (MyPHP's `renderProcessGone`, Chromium's
crashed, killed or out-of-memory renderer) recovers as Nook's
`webViewWebContentProcessDidTerminate` does (AGC-167): a tab no window shows
is unloaded, to load again when chosen, rather than starting a process in
the background; a shown one loads again 2, 4, 6, then 8 seconds on, the
delay keeping a new process from starting into the state that ended the
last; after 4 crashes within 30 seconds of each other it is left so, and
Reload tries again. The system's wake begins a new burst.

### Peek page ownership (AGC-193, M3.7)

Peek uses an untrusted Chromium WebView owned by the browser window and
inherits the window's named/default or private Chromium context. Subscribe
to `pageTitleUpdated` and `loadingChanged` before navigation; a Peek title
updates the overlay only, not the window title. Dismissal or setup failure
releases the preview WebView.

### Local CEF codec comparison (AGC-183, M5.4)

Chromium 158 rejects `proprietary_codecs=true` with Chromium-branded FFmpeg
while `media_use_ffmpeg` is enabled. The macOS arm64 experiment therefore
used Chrome-branded FFmpeg, which includes H.264/AAC software decoders; it
is not evidence that OS-only decoding works. The test kept the MyPHP SDK
pin: a disposable CLI-built app used the verified local framework payload
with its notices, then was re-signed and verified. No production cache or
profile was reused. The same payload passed a loopback progressive MP4
test (decoded H.264 video, AAC-LC audio signal and seek), a real Close Tab
menu dispatch, and a clean CEF shutdown. On 2026-12-20, per developer
confirmation, MyPHP pinned this build via GitHub Release
`cef-158.0.7-codecs-1` (CEF-46) so developer builds pick up H.264/AAC MP4
support and `0001-find-scroll-to-match.patch` automatically. Actual X
playback and release licensing or an OS-only alternative remain separate
gates.

### Built-in uBlock Origin compatibility (AGC-199, M3.10c / M5.1)

[Ardia v0.2.52](https://github.com/ardia-browser/ardia/tree/v0.2.52) is the
secondary product reference. Its [build script](https://github.com/ardia-browser/ardia/blob/v0.2.52/packages/ardiacore/scripts/ubo.sh)
vendors and patches the full `imputnet/uBlock` MV2 fork; its [desktop loader](https://github.com/ardia-browser/ardia/blob/v0.2.52/crates/ardia-app/src/content_blocker/mod.rs)
loads it as a component of a particular engine profile. The [NOTICE](https://github.com/ardia-browser/ardia/blob/v0.2.52/NOTICE)
distinguishes the GPL-distributed build and its Apache-2.0 app sources. The
[iPhone](https://github.com/ardia-browser/ardia/blob/v0.2.52/apps/iphone/ArdiaUI/Sources/ArdiaWeb/Host/ContentBlocker.swift)
and [Android](https://github.com/ardia-browser/ardia/blob/v0.2.52/apps/android/app/src/main/kotlin/com/ardia/android/filtering/AndroidBlocking.kt)
paths use platform-specific blockers, not the desktop extension runtime.

Nook v1.7.0's [FilterListManager](https://github.com/nook-browser/Nook/blob/v1.7.0/Packages/NookBlocker/Sources/NookBlocker/FilterListManager.swift)
and [BrowserManager+Blocker](https://github.com/nook-browser/Nook/blob/v1.7.0/Nook/Managers/BrowserManager/BrowserManager%2BBlocker.swift)
use a native list manager and hand rules to live pages rather than preloading
uBlock Origin as an extension. Keep the useful UX: rules available locally,
per-site control, and a usable last-known-good cache. Do not port its WebKit
compiler or Ardia's patches. Current AGC filtering is a native domain-suffix
blocker plus a limited local list parser; a `uBlock Filters` subscription is
not uBlock Origin. Persisted list selections are not the same as loaded
rules: the previous startup sync did not read `FilterLists` from disk, and
the base-domain update used to overwrite rules published by the C++ parser.
AGC-200 restores the cache once at startup before the first page and shares the
list manager across windows. It publishes one compiled native snapshot with
separate base, subscribed and exception sets; reading the cache needs no
network and changing the site allowlist cannot overwrite subscriptions.
Nook v1.7.0's [ContentBlockerManager](https://github.com/nook-browser/Nook/blob/v1.7.0/Packages/NookBlocker/Sources/NookBlocker/ContentBlockerManager.swift)
reconciles page rules and reloads after changing protection. AGC likewise updates
the current site and reloads using Chromium, without using its WebKit compiler.
MyPHP uses the CEF request initiator for a main frame resource when the frame
URL is unavailable during reload. Regular first-party exceptions never become
third-party resource exceptions, and are not inherited by Private windows.
Plain rules only: qualified ABP requests require a smarter engine and must
not be widened to all requests. HTTPS refresh caps body size, validates the
response and keeps the earlier file when an update fails.

Chrome's [MV2 timeline](https://developer.chrome.com/docs/extensions/develop/migrate/mv2-deprecation-timeline)
ends support at Chromium's Chrome 139 generation; Chrome's MV3
[`declarativeNetRequest`](https://developer.chrome.com/docs/extensions/reference/api/declarativeNetRequest)
is the route for modern store extensions, not proof of full uBO support.
The oldest MyPHP extension integration is a process startup argument with
no per-context policy input or load result. An actual native package test
must establish behavior before any production bundle or UI promises.
Evaluate a scoped native component in MyPHP first; keep product preference
and site controls as ordinary PHP state and leave request matching and
script execution to Chromium/the component, not PHP. Do not combine two ad
blockers or silently substitute Lite. Pin and review the component and its
updater, preserve CEF sandbox/TLS and separate profiles, and expose no PHP
bridge to the extension.

In the signed CEF 158.0.7 `codecs-4` fixture, the raw flag enabled the MV3
rule in both Default and Work even though the product metadata named Work
only. The request was allowed in Private; the metadata opt-in is not a
native capability. A separate MV2-only probe did not complete navigation;
a process sample found `UnpackedInstaller::ReportExtensionLoadError` in a
synchronous `NSAlert`. This is a synthetic compatibility test, not a test
of the upstream uBlock package. The product now sends only shared MV3
paths, clears an inherited flag when it has none, and refuses new MV2
installs for this SDK instead of risking a startup hang. Existing catalog
entries are not deleted or broadened to other profiles. The signed probe
checks the raw behavior separately from the product startup policy.

### Native extension installation and bundled-component probes (AGC-203)

Nook v1.7.0's [installation flow](https://github.com/nook-browser/Nook/blob/v1.7.0/Nook/Managers/ExtensionManager/ExtensionManager%2BInstallation.swift)
keeps store-source information, consent, context registration and update rollback separate. It needs its own downloader for WebKit; AGC uses the pinned Chromium 158 `WebstoreStandaloneInstaller` and its normal metadata, permission dialog, installed-profile policy and signed CRX pipeline instead. `Extensions > Install Extension` is only enabled on a current HTTPS Chrome Web Store listing when the runtime advertises the bridge. Chromium independently verifies the committed listing and the requested ID, requires a regular profile, and owns the prompt and download. No spoofed page JS, direct CRX download fallback, custom signature parser, or bypass of the store's package checks. The custom engine is still a local candidate; the published SDK is not changed.

For the bundled blocker, Chromium 158 still exempts its built-in component location from the legacy user-extension check. The explicit test path uses the normal component loader, one known publisher identity and version, and only its signed bundle directory; the generic MV2 user-extension restriction is unchanged. The staging script verifies the pinned upstream 1.78.0 ZIP and keeps license and source notices, adds its public component identity and narrows host permissions to Web schemes. The signed fixture observed registration in Default and Work. A third-party script was allowed on Default's first navigation but blocked after the component had warmed up; the cosmetic target remained visible. Registration is not a readiness barrier. The next slice needs a verified ready signal after the filter engine starts and a first-navigation gate, not a fixed delay. Do not enable it at product startup until offline request/element filtering, permission scope, Private, pause/resume, upgrade and distribution gates pass.

### Chromium profile migration (AGC-201, M5.1)

Nook v1.7.0's [ImportStage](https://github.com/nook-browser/Nook/blob/v1.7.0/Onboarding/Stages/ImportStage.swift)
uses explicit browser tiles, and [ImportManager](https://github.com/nook-browser/Nook/blob/v1.7.0/Nook/Managers/ImportManager/ImportManager.swift)
keeps Arc's extension offers separate from stored browser data. It has no
Chrome tile or Chrome profile history import at that revision. AGC adds a
Chrome tile using the existing picker and writes only to the active Space or
persistent Profile. The source adapter follows Chromium's [bookmarks JSON](https://github.com/chromium/chromium/blob/main/components/bookmarks/browser/bookmark_codec.cc)
and [history `urls` table](https://github.com/chromium/chromium/blob/main/components/history/core/browser/url_database.cc).
Read the selected folder's `Bookmarks`, read-only `History` and bounded extension manifest labels only;
no installation discovery, cookie or password access. Reject linked source
files and invalid or unsafe URLs. Limit parsing and push source history order,
filters and limits down to SQLite. An indexed profile+URL lookup merges
summaries in a batch without creating artificial visits; older imported
records cannot overwrite newer local history. Installation is separate. The window keeps profile-scoped review suggestions in memory, with no code or paths copied. Only a Store manifest update URL, syntactically valid ID and explicit opening of the fixed Store origin qualify. Use Chromium's current registry rather than those suggestions for management.

### AGC-205 — candidate readiness and registry ownership

Follow the Nook installation / import references above and Chromium 158's `ExtensionRegistry`, `ExtensionRegistrar`, `ExecuteCodeInTabFunction` and `ExtensionHost`. Alloy lacks Chrome's `WindowController`, so `tabs.insertCSS` previously reported an unknown error despite uBO computing matching selectors. For CSS only, require a real primary Alloy tab and the existing Chromium frame / host permission checks. Do not relax script execution. Exclude background pages without a CefBrowser from CEF's browser-info wait.

Registration can trigger a first-install reload. In the signed component a hook after `webRequest.start()` checks both rule counts. A regular profile's fixed background host receives only a bounded, exact-origin settings message. Its title acknowledges a fresh policy generation, not a URL or data from a tab. Wait before navigation, with a deadline; never use a warm-up delay as proof. Keep the existing native protections for Private, which never loads the regular component. Cached native lists and uBO can overlap in regular windows; no unified uBO list editor is claimed.

The registry bridge lists only internal Web Store installations. Only the user-action disable reason may be cleared. Policy, disabled-after-upgrade state and uninstall restrictions remain Chromium's responsibility. Do not allow user changes to component or unpacked extensions through the Store bridge.

### AGC-206 — iPadOS feasibility and engine boundary

Apple's [App Review guideline 2.5.6](https://developer.apple.com/app-store/review/guidelines/#software-requirements)
requires WebKit by default. Its [alternative-engine program](https://developer.apple.com/support/alternative-browser-engines/)
has regional entitlements, not a portable path for desktop CEF. `ipad/` has
its own entry, bundle ID and app container. It explicitly selects WKWebView
and does not start the desktop app, CEF plugins, or its profiles. The UI and
session state are PHP; rendering stays in system WebKit through MyPHP. There
is no parsing or persistence workload to offload in this slice.

Nook [v1.7.0 `RootView+iPad`](https://github.com/nook-browser/Nook/blob/v1.7.0/NookiOS/RootView%2BiPad.swift)
uses a persistent sidebar and a detail view for the selected session at regular
width, with browser controls at the bottom of the sidebar. Its
[`BrowserModel`](https://github.com/nook-browser/Nook/blob/v1.7.0/NookiOS/BrowserModel.swift)
owns the window/selection and its [`BrowserModel+TabActions`](https://github.com/nook-browser/Nook/blob/v1.7.0/NookiOS/BrowserModel%2BTabActions.swift)
hides unsupported windowing. [Chrome on iPad](https://support.google.com/chrome/answer/2391819?co=GENIE.Platform%3DiOS&hl=en)
uses a directly selectable strip and a separate tab switcher; neither desktop
CEF nor Chrome's chrome is reused. This first fixture tests Nook's split and
per-tab ownership, not toolbar geometry, address controls, Spaces, or pixel
parity. Its toolbar only manages fixture tabs.

MyPHP v1.218.1's [`iOS/Page.php`](https://github.com/owner888/myphp/blob/v1.218.1/src/Platform/iOS/Page.php)
and [iOS launcher](https://github.com/owner888/myphp/blob/v1.218.1/src/Platform/iOS/launcher/main.m)
do not wire the declared navigation decision, commit and failure hooks to a
WKNavigationDelegate; history availability and loading queries are stubs.
The native launcher also registers a message handler, so marking `PageOptions`
untrusted is not proof of native bridge absence. AGC uses only static synthetic
HTML under a restrictive CSP, binds no IPC, and has no external URL input.
Do not replace native navigation decisions with PHP string checks or injected
script when enabling public websites. The backend must qualify first (M5.5b).

### AGC-207 — iPadOS portrait and landscape (layout policy superseded by AGC-208)

Nook v1.7.0 [`RootView`](https://github.com/nook-browser/Nook/blob/v1.7.0/NookiOS/RootView.swift)
chooses compact or split chrome from the scene's available size class and
reuses the selected session's WebView in either layout. AGC uses the available
window aspect ratio, not the device sensor: landscape opens the tab sidebar,
portrait defaults to a wider document, and each keeps its own in-memory sidebar
preference. This is an intentional deviation from Nook's regular-width default.
MyPHP's `NavigationSplitView` provides the toggle and a single-column tab list
when the window is compact. The compact tab list also exposes New Tab so closing
the last page does not strand the user. Rotation does not change tab selection,
create or reload a WebView, switch engines, or persist anything; WebKit lays out
the same document in the newly available space. No custom orientation hooks are
installed and there is no new rendering or data path to offload. The app
requires MyPHP's iOS launcher to wake its on-demand frame scheduler on native
bounds and safe-area changes. Without this, UIKit resized a resting window
while Metal and the embedded WebView retained the old layout until another
event requested a frame.

### AGC-208 — Let MyPHP own the adaptive sidebar

AGC-207's application-level `GeometryReader`, size thresholds and
orientation-specific preferences duplicated decisions already made by MyPHP.
Keep the earlier Nook reference for one browser model, a shared tab outline and
one WebView per tab. The preview now declares just one `NavigationSplitView`
with `ListView(id:, selection:)` and one visibility binding. MyPHP owns the
sidebar toggle, regular split and compact navigation stack. `New Tab` belongs
to the sidebar's toolbar so the same action is available at the root of the
compact stack, including after closing the last tab. A full-size portrait iPad
can use both columns; the user's visibility choice survives rotation without
an orientation-specific default. The target remains iPad-only; using a shared
component does not qualify another platform's browser engine or package.
IOS-RESIZE-01 still applies because the framework must deliver the new bounds.
A root split revealed a shared framework bug: the sidebar toggle's absolute
position referenced the parent's padding box and overlapped the status bar.
UI-SPLIT-01 anchors it inside the split container; the app supplies no wrapper.

### AGC-209 — Share the browser shell, not the engine bootstrap

Nook v1.7.0 (`d4cc502`, `RootView`, `RootView+iPad` and `BrowserModel+TabActions`
above) preserves one selected session when the layout changes. The shared
`view.php` now owns one `NavigationSplitView`, `ListView`, stable tagged tab
label, native page view and open/close actions. `BrowserTabs` owns identity,
selection, order and adjacent selection on close. Its random session keys keep
the existing 16-byte hex format without importing a Chromium profile. A
`Binding` maps compact Back's `null` to the model's empty string. A workspace
adds the existing mixed Space outline, favorites, page tools and overlays
through `src/Views/Browser{Workspace,TabRows,WorkspacePage,WorkspaceChrome}.php`.
The bounded fixture has only ordinary data rows. Neither target tests window
sizes to decide navigation. Custom desktop drag and palette positioning still
use geometry; they do not choose the navigation layout.

The MyPHP CLI's Chromium flag applies to an entire project. `stage-ipad.sh`
creates a fresh project from an explicit allowlist instead of symlinking
sources or accidentally booting the desktop app. Only the tab model and
root view are shared with this isolated WKWebView target. No engine fallback,
new storage or compute-heavy work is needed. The installed app must be
repackaged after the local MyPHP launcher change; no PHP ABI change.

### AGC-210 — Initialize the command draft in the tab action

Nook v1.7.0 `CommandPalette/CommandPalette.swift` stores the prefill before
deferring visibility; `CommandPaletteView.swift` observes it. The isolated
macOS saved-tab test failed on both the baseline and the refactor: after
Cmd+L → dismiss → Cmd+T the prefill was empty but suggestions still filtered
on the previous page's URL. Set draft text and prefill in `beginAddress`
before any frame can query suggestions. Focus still follows the visible
palette. This is app state, not Chromium navigation or a new UI.

### AGC-211 — A single workspace for both engine entries

The earlier AGC-209 shell still short-circuited before `BrowserWorkspace`
for `PreviewState`. That bypassed the actual tab outline, address editor,
Spaces, create menu and Library. Both entries now use `BrowserState` and
the same root, workspace, page, rows and chrome. `Device::isTouch()` keeps
the existing page toolbar reachable without pointer hover and centers the
palette over the window, not over a presumed second column. It does not
choose the layout. `NavigationSplitView` remains responsible for that.

Rechecked Nook v1.7.0 (`d4cc502`) `NookiOS/RootView.swift`,
`RootView+iPad.swift` and `BrowserModel+TabActions.swift`: keep one active
session, sidebar choice and page ownership through size changes. See AGC-206
for Chrome on iPad, WebKit requirements and the different native controls.
No new Chrome surface or native hot path is needed. This reuses the existing
workspace rather than reimplementing either product's chrome.

CEF creation, profile preparation, listeners and history restore moved to
`BrowserStateChromium`. Only the iPad entry provides `WebKitPreview`, with
a fresh in-memory store, no private/sibling context or blocker, and a page
factory that accepts a window but **no URL or HTML input**. The model owns
the resulting WebViews, tab order, split and close on both paths. Product
record IDs retain their 32 lowercase hex characters without CEF. Desktop
launch, sign-in store, updater, MCP and extensions are not started by the
preview. App navigation, search submission, Peek, remote splits and auxiliary
fetches are gated off. The preview creates up to twelve local documents;
its model address stays `about:blank`. This is not a WKNavigationDelegate
policy or a claim of zero native bridge access. M5.5b remains a prerequisite
for real browsing.

Compared with the old data-only preview, the mixed sidebar exposed a
framework gap: grouped tagged rows displayed in a compact stack but did
not write selection. MyPHP UI-SPLIT-02 restores typed tags without turning
ordinary actions into choices. This is a local change after v1.218.2.
Earlier simulator screenshots cover AGC-209, not the full workspace.

### AGC-212 — Native page events without an iPad-specific toolbar

Nook v1.7.0 (`d4cc502`), `Packages/NookWeb/Sources/NookWeb/`
[PageSession+Navigation.swift](https://github.com/nook-browser/Nook/blob/d4cc502/Packages/NookWeb/Sources/NookWeb/PageSession%2BNavigation.swift)
and `PageSession+UIDelegate.swift`: distinguish provisional failure, commit,
completion, and cancellation; decide new-window and permission requests
separately. Chromium iOS [WebStateObserver](https://chromium.googlesource.com/chromium/src/+/main/ios/web/public/web_state_observer.h)
and [NavigationManager](https://chromium.googlesource.com/chromium/src/+/main/ios/web/public/navigation/navigation_manager.h)
also distinguish same-document changes, network activity, last commit and
history availability. No new browser controls or custom rendering required.

`BrowserStatePageEvents` registers the same weak page-owner listeners for
title, commit, loading/back/forward, completion, failure and process exit.
A bundled `about:blank` commit is the fixture itself, not Chromium's initial
blank. Preserve its title and keep it out of desktop history, script
injection and crash recovery. Reload reissues the bundled HTML through
MyPHP; the preview refuses all document-initiated navigation. No URL input
is passed to WebKit. CEF-only services remain on their original path.

MyPHP IOS-WK-01 supersedes the AGC-206 stub observations in source. The
isolated launcher has no message handler, uses separate nonpersistent
stores, and gates native action/response decisions. These are not proof
that redirects cannot make off-origin requests or that every permission
can be denied on all supported iPadOS versions. Keep the restrictive CSP
and the product gate. The desktop WebKit probe is not an iPadOS run.

### AGC-213 — Exercise the iPadOS engine without packaging the UI

Revisited the AGC-212 navigation boundary: an app veto is not proof that
WebKit honored it. An iPadOS simulator CLI host runs the real MyPHP launcher,
PHP Embed, pinned SQLite and `BrowserState` with a window shell that has
no UIKit scene or renderer. Register listeners before the next phone turn.
Read actual DOM state via the test host, never inject a security policy.
The native probes are separate from product views: WebKit's simulated HTTPS
responses carry only synthetic data and a real loopback TLS server presents
an untrusted certificate. No CA is installed. The product still loads only
bundled HTML.

Vetoing a local hash jump in PHP still allowed WebKit to change the address;
MyPHP now rejects bundled links synchronously. Closing a tab with an
evaluation in flight left an orphaned native result. IOS-WK-02 discards it
without dropping another tab's answer. The regression checks both PHP state
and the native queues at exit. This is engine and lifecycle evidence, not
a screenshot, system-permission test or app-sandbox acceptance.

### AGC-214 — Stop before commit preserves the visible document

Nook v1.7.0 (`d4cc502`) `Packages/NookWeb/Sources/NookWeb/PageSession.swift`
stops the primary view and returns to idle; `PageSession+Navigation.swift`
also accounts for policy cancellation without a load failure. Chromium iOS
`ios/web/public/web_state.h` exposes `Stop`, `IsLoading` and the last
committed URL separately; `web_state_observer.h` warns that navigations
may overlap. Reuse our toolbar and `BrowserState::stop` without a timer,
new UI or application-level navigation policy.

The regression issues Stop on the first real `loadingChanged(true)`.
WebKit stopped, then the framework's deferred reload started again.
MyPHP IOS-WK-03 ties that replay to the original native policy decision.
Check both DOM and model, then force a new reload during the next load:
the same view gets exactly one fresh document. This is a pre-commit
guarantee, not a rollback after commit.

### AGC-215 — Which origin owns a redirect?

Nook v1.7.0 (`d4cc502`) `Packages/NookWeb/Sources/NookWeb/PageSession+Navigation.swift`
persists the final committed page, not a provisional URL. Chromium iOS
`ios/web/public/navigation/web_state_policy_decider.h` distinguishes request
and response policy and warns that a redirect can carry the previous frame's
origin. `ios/web/public/web_state_observer.h` separates redirect from completion.
Use MyPHP's native provisional identity, not a PHP URL comparison or the old
tab address. The two-port test checks actual GETs independently of commit.
Only the probe uses HTTP; neither the launcher nor the product admits it.

### AGC-216 — A response denial is not a request veto

Nook v1.7.0 (`d4cc502`) `PageSession+Navigation.swift` checks attachment
disposition and main-frame MIME support before handing off to downloads.
Chromium iOS `ios/web/public/navigation/web_state_policy_decider.h` separates
response decisions from request decisions. Here the restricted preview must
cancel, not start a download. The server already received the request. Keep
the committed document and report the final response URL once; deduplicate
by WebKit navigation in MyPHP, not by URL or code in the shared browser UI.

### AGC-217 — A request is not its URL

Nook v1.7.0 (d4cc502) PageSession+Navigation.swift restores the committed
address on provisional failure and distinguishes cancellation from errors.
Chromium iOS ios/web/public/web_state_observer.h warns that a second navigation
can start before the first finishes and that loading is separate from commit.
Use MyPHP's per-navigation identity, not a URL comparison or a debounce in
BrowserState. The simulator compared the actual committing WKNavigation to
the second request, including equal URLs. A superseded failure must not hide
a genuine error on the new request. No changes to the shared UI or input gate.

### AGC-218 — History restoration and reload are distinct

Nook v1.7.0 (`d4cc502`) `PageSession.swift` uses the primary view for Back
and Forward. `PageSession+Navigation.swift` refreshes navigation state on
commit, finish and failure. Chromium iOS `ios/web/public/navigation/navigation_manager.h`
separates the last committed item, relative traversal and reload. Keep one
WebKit view and use native history flags. MyPHP's same-origin HTTP probe
checks live document state independently of history length. The browser
test replays toolbar snapshots through the native event decoder without
giving the local preview a network entry point. This is not a keyboard,
touch or persistent session test.

### AGC-219 — Only a host command may traverse origins

Nook v1.7.0 (`d4cc502`) `PageSession.swift` issues native Back/Forward;
`PageSession+Navigation.swift` distinguishes history actions from URL
rewrites. Chromium iOS `ios/web/public/navigation/navigation_manager.h`
separates committed items from relative traversal. Keep the shared browser
commands. MyPHP checks the specific adjacent WebKit item and the identity
of the host command. A page's history script has the same action type but
no such identity. Vetoes remain possible and the cursor can roll back after
loading ends. Never reconstruct the URL from tab state to simulate Back.

### AGC-220 — Do not delay history traversal to preserve a scroll offset

Nook v1.7.0 (`d4cc502`) `PageSession+SwipeBack+macOS.swift` notes that
manual restoration can defeat snapshot timing. Its macOS private gesture
workaround is not appropriate on iPad. Chromium iOS `navigation_item.h`
describes text-fragment anchors for a different case, cross-device restore.
Here the same live WKWebView holds both pages. Keep the correction inside
MyPHP, keyed to a native item rather than URL, not in BrowserState or the
address bar. Test both UIKit and the document immediately after traversal.
Do not override a manual page or assume the same geometry after rotation.

### AGC-221 — The visible section, not the old pixel offset

Nook v1.7.0 (`d4cc502`) `PageSession+SwipeBack+macOS.swift` discusses manual
restoration, not iPad reflow. Chromium iOS `navigation_item.h` describes
text-fragment anchors for cross-device restoration, not this live view.
Follow WebKit's relative-center approach in MyPHP. Keep the same view and
avoid browser breakpoints, text capture and page-script scrolling. The
fixture checks the section at the center of a responsive document, CSS
dimensions and UIKit geometry. Changing native pageZoom in a different web
process need not change the cached article; check the actual rendered scale.

### AGC-222 — Shared page zoom commands

[Nook v1.7.0 ZoomManager](https://github.com/nook-browser/Nook/blob/v1.7.0/Nook/Managers/ZoomManager/ZoomManager.swift)
steps from the current page factor and keeps site preferences separate.
[Chromium iOS FontSizeTabHelper](https://chromium.googlesource.com/chromium/src/+/main/ios/chrome/browser/web/model/font_size/font_size_tab_helper.mm)
handles text zoom, including a script fallback, not our whole-page command.
Keep the existing 50–200% ladder and reset in `BrowserState`; MyPHP
applies `WKWebView.pageZoom` without page scripts. The current factor
includes queued changes so fast commands advance. A factor alone does
not prove reflow: check the CSS viewport width after the command. The
built-in previews have no site host and do not save preferences.

### AGC-223 — One find bar, native results

Nook v1.7.0 (`d4cc502`) `FindManager.swift` keeps the query across session
changes; `PageSession+Navigation.swift` decorates DOM text with scripts.
Keep the former behavior without copying the latter. `FindBarView.swift`
uses an 8 pt gap, 160 pt field, and chevron and close actions. We keep
the existing 190 pt field, count and Match Case control. There was no
equivalent NookiOS action in the tag. The touch detail toolbar adds Find
in page since the desktop Edit menu isn't available. `ViewThatFits` can
stack controls below the query in a narrow detail. No device thresholds.

[Chromium iOS](https://chromium.googlesource.com/chromium/src/+/main/ios/web/find_in_page/find_in_page_manager_impl.mm)
uses UIKit find interaction and polls its active session. For the shared
MyPHP bar, use WebKit's public UIKit search ranges and completion instead
of presenting a second navigator. The app receives only a count and
one-based active index. On commit invalidate stale state, then search
the selected document on finish. No injected search scripts, IPC access
or new URL permissions. Desktop CEF continues to own its find commands.

### AGC-224 — Separate HTTPS evidence from application access

Nook v1.7.0 `PageSession+Navigation.swift` delegates authentication and
otherwise uses system default handling. Chromium iOS
[CRWWKNavigationHandler](https://chromium.googlesource.com/chromium/src/+/main/ios/web/navigation/crw_wk_navigation_handler.mm)
and [CRWSSLStatusUpdater](https://chromium.googlesource.com/chromium/src/+/main/ios/web/security/crw_ssl_status_updater.mm)
distinguish certificate trust from the secure-content flag. Keep WebKit's
default server trust and reject other challenges. Do not import exceptions.

Only an explicitly selected MyPHP simulator fixture requests example.com.
It checks the committed chain for that host and the secure-content flag,
separately from the absence of the app bridge. This uses neither the
temporary HTTP adapter nor a product allowlist. The preview still has
no URL argument on its document factory. Certificate success says nothing
about OS permissions or the packaged browser sandbox.

### AGC-225 — A tab is not a shared website profile

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/Profile.swift` and
`BrowserConfig.swift` associate a store with a profile and explicitly
clear ephemeral profile data. Chromium iOS
[WKWebViewConfigurationProvider](https://chromium.googlesource.com/chromium/src/+/main/ios/web/web_state/ui/wk_web_view_configuration_provider.mm)
owns an in-memory store per off-the-record browser state. Our preview
instead scopes one nonpersistent store to each isolated WebView. Reuse
the view across layout changes. Destroy it on close. Never purge a global
store or copy cookies between views to emulate a shared login.

The synthetic loopback fixture checks HTTP request cookies, same-origin
storage and weak object release. The product still renders only local HTML:
its separate Embed test checks fresh tab state and PHP/native ownership.
A Cache Storage miss on reload also reproduced in a plain nonpersistent
WKWebView. Do not promise offline persistence or switch to disk storage.
Weak references do not establish forensic erasure or process termination.

### AGC-226 — Keep the tab, not a failed renderer

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/PageSession+Navigation.swift`
unloads hidden pages, bounds visible retries and handles missing history.
Chromium iOS [navigation handler](https://chromium.googlesource.com/chromium/src/+/main/ios/web/navigation/crw_wk_navigation_handler.mm)
clears frame state; [SadTabTabHelper](https://chromium.googlesource.com/chromium/src/+/main/ios/chrome/browser/web/model/sad_tab_tab_helper.mm)
defers background reloads and distinguishes repeated failures. Its
[SadTabView](https://chromium.googlesource.com/chromium/src/+/main/ios/chrome/browser/sad_tab/ui_bundled/sad_tab_view.mm)
uses 24 pt insets and a 600 pt maximum content width. The gated preview
uses our existing localized error surface (32 pt padding, 420 pt text
limit) and split-pane retry action, not a new imitation of Chrome's error
page. No screenshot or visual parity claim. Desktop crash policy is unchanged.

Do not pop a global alert, discard the store, navigate to a placeholder
or start a retry loop. Keep the error until a new commit. WebKit has no
history item to reload after losing a base-less page. MyPHP handles the
committed source and native cancellation. If no document ever committed,
the preview factory uses its own number keyed weakly by view, never the
editable tab title, an address or website data. Only the user initiates retry.

### AGC-227 — Permission decisions stay in the isolated delegate

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/PageSession+UIDelegate.swift`
separates quiet reader pages from interactive capture and distinguishes
popup configurations. Its combined request needs both permissions.
Chromium iOS [CRWWKUIHandler](https://chromium.googlesource.com/chromium/src/+/main/ios/web/web_state/ui/crw_wk_ui_handler.mm)
routes capture and location requests to a permission presenter. The
preview has no grant UI, secondary window or stored site allowlist. It
uses the MyPHP WKUIDelegate denials, not desktop handlers or a script
shim. A missing API is not a denial; file and location decision hooks
are public only from iOS 18.4 and 27 respectively.

MyPHP tests real WebKit requests from one synthetic origin with a visible
test window, temporary usage strings and no PHP bridge. The browser test
separately exercises its own built-in document and shared tab model. No
camera or microphone metadata, app permissions or network access were
added to the product. Simulator activation is not a physical tap.

### AGC-228 — Measure what reaches the server

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/TabsController+Lookup.swift`
and `PageSession.swift` distinguish quiet reader frame policy from rules
installed before first load. Chromium iOS
[configuration provider](https://chromium.googlesource.com/chromium/src/+/main/ios/web/web_state/ui/wk_web_view_configuration_provider.mm)
and [rule list provider](https://chromium.googlesource.com/chromium/src/+/main/ios/web/web_state/ui/wk_content_rule_list_provider.mm)
also manage resource rules separately from navigation. No UI change.
Do not copy host patterns or equate a URL filter with DNS or network isolation.

The preview supplies the entire document, including a CSP before resource
references. Exercise that document with a dedicated loopback listener
before and after a simulated process loss. Verify listener readiness with
a positive connection, then check six policy reports and the empty accept
queue. Independently compare two WebKit loopback documents with and without
the policy. Unreadable cross-origin responses can still represent actual
requests. A website controls its own CSP, so this does not qualify remote
content. Any additional resource enforcement belongs in native MyPHP, not
a PHP URL parser or page script.

### AGC-229 — Require native rules for the offline preview

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/PageSession.swift` attaches
reader rules before loading. `Packages/NookBlocker/Sources/NookBlocker/ContentRuleListCompiler.swift`
uses cached compilation. Chromium iOS
[WKContentRuleListProvider](https://chromium.googlesource.com/chromium/src/+/main/ios/web/web_state/ui/wk_content_rule_list_provider.mm)
separates successful updates from compilation failures. We use MyPHP's
existing ContentRules API and WebKit's public native matcher. No new UI,
per-request PHP filtering, general content blocker or desktop policy change.

The preview has no network requirement. Compile two scheme rules during
startup and pass the result in each page's options, keeping the document
CSP and navigation delegate. The application may show the workspace on
failure, but the factory must not create a native tab without its list.
A headless tab has no WebView. MyPHP owns the compiled cache and view-local
installation. The test host replaces only the test document to check a
script request without CSP after simulated recovery. URL matching alone
does not classify DNS answers or guarantee network isolation for websites.

### AGC-230 — Test selective access outside the application

Nook v1.7.0 `TabsController+Lookup.swift` builds reader URL blocks and
`PageSession.swift` installs them before loading. Chromium iOS
[WKContentRuleListProvider](https://chromium.googlesource.com/chromium/src/+/main/ios/web/web_state/ui/wk_content_rule_list_provider.mm)
updates controller lists. Neither is a reason to grant network access
to our fixed preview. WebKit's
[CachedResourceLoader](https://github.com/WebKit/WebKit/blob/main/Source/WebCore/loader/cache/CachedResourceLoader.cpp)
checks content extensions; test actual execution even when a resource
does not need another network request.

Only independent MyPHP fixtures make exceptions. No per-request PHP,
UI changes or changes to Chromium. Compare script execution and both
loopback ports across redirects and a rule update without a reload.
Online Fetch results are not remote server logs. In the real preview
factory view, remove only the test document CSP and attempt HTTP and
HTTPS scripts plus WS and WSS against a disposable local listener.
These checks do not establish a DNS or device local-network boundary.

### AGC-231 — Local network privacy is not a WebKit boundary

Nook v1.7.0 `TabsController+Lookup.swift` builds reader host rules and
`PageSession.swift` installs them. Chromium distinguishes IP address spaces
in [ip_address_space_util.cc](https://chromium.googlesource.com/chromium/src/+/main/services/network/public/cpp/ip_address_space_util.cc).
The iOS WebKit URL matcher does not provide that address classification.
Apple's [TN3179](https://developer.apple.com/documentation/technotes/tn3179-understanding-local-network-privacy)
says WKWebView traffic does not require local network access and Simulator
does not implement local network privacy. Do not add a usage string or
depend on a system denial to keep pages offline.

The test host checks the same port over both loopback families. The
browser makes no host exceptions. Keep filtering in WebKit, not a PHP
resolver or a copied host list. No UI, runtime, ATS or permission change.
Loopback receipts say nothing about LAN delivery or native app consent.

### AGC-232 — Use the actual iOS PHP stream resolver

The AGC-231 test host temporarily supplied an IPv6 listener because the
bundled PHP stream implementation fell back to IPv4. This is a build
defect, not a browser feature or UI policy. MyPHP IOS-WK-21 enables
the system resolver in both iOS PHP builds. The browser smoke test now
binds IPv4 and IPv6 with `stream_socket_server()` and polls the two
listeners together. No native test socket shim or application FFI remains
for this check. WebKit still owns page networking. The PHP resolver
cannot enforce a policy on addresses used by WebKit.

### AGC-233 — Keep unsupported WebKit configurations local

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/PageSession+UIDelegate.swift`
cancels file panels for agent pages. Chromium iOS
[CRWWKUIHandler](https://chromium.googlesource.com/chromium/src/+/main/ios/web/web_state/ui/crw_wk_ui_handler.mm)
checks iOS 18.4 and client support for custom file panels. WebKit's
public SDK adds geolocation decisions and main-frame navigation identity
in iOS 27. A missing callback is not a denial.

MyPHP checks SDK and OS before an isolated host URL request. No device
branch or alternate UI belongs here. Keep the same local preview, CSP
and content rules on every version. The smoke test deliberately calls
the page directly, not the address bar, then verifies error delivery,
DOM retention and a genuine reload in the same tab. This requires the
updated launcher and PHP source, not another PHP runtime rebuild.

### AGC-234 — Tab-local WebKit failures

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/{PageLoadError,PageSession+Navigation}.swift`
distinguishes error domains and keeps the committed URL after a failed
provisional request. `Nook/Components/WebsiteView/LoadErrorView.swift`
and `Browser/Window/SplitPaneView.swift` use native retry controls.
Chromium's [localized errors](https://chromium.googlesource.com/chromium/src/+/main/components/error_page/common/localized_error.cc)
associate network failures with localized headings and actions. Keep
our existing desktop copy, 420-point text width, 32-point padding and
compact split treatment. No new layout, artwork or WebKit HTML error page.

Only interpret Foundation codes under NSURLErrorDomain. Discard the
attempted address and raw description. When a live document remains,
keep its DOM and use the selected tab's existing Toast rather than
replacing the page. A background failure cannot interrupt another tab.
Without a usable document, use the same loadError data and Try Again
handler as the workspace. The preview never uses a rejected address,
CEF automatic retries or certificate overrides. Only a commit restores
the page. No per-request callbacks or database queries were added.

### AGC-235 — Split ownership through resize and recovery

Nook v1.7.0 `Nook/Managers/SplitViewManager/SplitViewManager.swift`
loads both panes, selects the current item on entry and keeps the other
item on separation. `Nook/Components/Browser/Window/SplitPaneView.swift`
attaches the error overlay to the session. Chromium's
[MultiContentsView](https://chromium.googlesource.com/chromium/src/+/main/chrome/browser/ui/views/frame/multi_contents_view.cc)
separates the active contents from the arrangement and resize ratio.
CEF and WKWebView do not provide that browser shell. Keep the existing
shared two-pane layout and stable tab IDs. No new storage or rendering
work in PHP: WebKit still owns each document, zoom, layout and search.

A pane's toolbar close is deferred. Verify both sides and the current
selection before acting; never separate a replacement pair. All paths
that discard a pair retire its hover, selection memory and drag origin.
A new pair remembers its selected tab immediately. From another tab it
resumes that pane; from an empty selection use the half actually chosen.
On iPad, finish the find handoff before the next WebKit event. Preserve
desktop deferred dispatch. Exercise the PHP tree and native placement
separately: the offscreen fixture does not prove UIKit hit testing or
actual window composition.

### AGC-236 — Fit the pane toolbars to the space actually available

Nook v1.7.0 `Nook/Components/WebsiteView/WebsiteView.swift` derives both
rectangles from one divider and keeps the panes mounted. Chromium's
`MultiContentsView::ClampToMinSize` transfers space between the panes.
Neither supplies a two-page layout via CEF or WKWebView. Our shared
workspace already measures the detail with GeometryReader. Subtract
both gutters and the divider once, then constrain the **displayed**
split, not the user's preferred ratio. Reserve the existing four-button
toolbar on either side so changing focus does not move the pages.
When even that cannot fit, share the width equally and reduce the gaps
between buttons. Drag from the visible boundary. This is constant work
on two widths, not a device breakpoint or a change to navigation.
No new native API, storage or page instances.

### AGC-237 — Pressing inside a native split page

Nook v1.7.0 `Nook/Utils/WebKit/FocusableWKWebView.swift` activates
the owning session on mouse down before continuing normal input.
Chromium distinguishes the active contents in `MultiContentsView`;
our CEF host already sends Page `mouseDown`, not incidental focus.
Use the same BrowserPageOwner and pane selection code for both. A press
after compact Back, after the pair is gone, or on a failed document
must not activate a tab. No change to Nook-style focus rings or chrome.

An iPad WebView is a UIKit overlay. The enclosing declarative view
does not receive its touches. MyPHP IOS-WK-24 reports a touch beginning
from the native gesture delegate filter and refuses it for its observer.
No injected pointer handler, competing recognizer action, focus request
or touch coordinates in PHP. Treat the notification as asynchronous and
idempotent. It can precede a scroll, not evidence of a completed tap.
Real gesture arbitration remains a window and hardware check.

### AGC-238a — Browser compatibility starts at iOS/iPadOS 26

The browser must support 26.0, including remote browsing. This is a
product requirement, not a change to MyPHP's generic deployment target,
a requirement to build with an old SDK, or a new iPhone target.
In the 27.3 SDK, `WKNavigationAction.mainFrameNavigation`,
`WKNavigationResponse.mainFrameNavigation` and the WKUIDelegate
geolocation decision callback are available from iOS 27.0. The current
isolated URL guard depends on them. A 26-compatible implementation must
qualify navigation ownership and location handling independently, without
assuming a URL identifies a navigation or treating a missing permission
callback as a denial. Keep the same workspace, no trusted view fallback.

### AGC-238b — Separate the 26.x baseline from the full 27+ suite

The full suite exercises real TLS, network receipts and the location
delegate. Those probes assume the 27+ URL path works, so they cannot gate
running even the local workspace on 26. Keep the full suite as the default.
The opt-in local lane checks the actual runtime separately from the SDK.
The browser fixture reads the OS major and URL capability from the test
host, verifies the expected combination and tests refusal against an
unused loopback listener on unsupported combinations.

WebKit's `WebPageProxy::requestGeolocationPermissionForFrame` also has
an iOS page-client path. A visible secure loopback page in a temporary
27.2 CLI probe without the new delegate did not return a position or
error within six seconds, even with a restrictive server header. With
the normal delegate it returned permission denied. This is not evidence
that 26 denies access. Do not change trust or rely on absent usage text.

### AGC-238c — Verify local fragments on the actual 26.0 runtime

The installed iPadOS 26.0 simulator exposed a Foundation serialization
difference not reproduced on 27.2 with reduced SDK capabilities. Keep
the fix in MyPHP, not in the address bar. After `history.replaceState`
the native page address must match the document URL exactly, with no
second commit or loss of DOM state. A subsequent reload still uses the
bundled document. No change to navigation grants, profile or UI.

### AGC-238d1 — Keep location declarations out of the iPad target

Nook v1.7.0 `Packages/NookSettings/Sources/NookSettings/SitePermission.swift`
keeps location at the app level when there is no per-site decision.
Chromium's per-origin permission settings do not give an iOS 26 WKWebView
that missing callback. [Apple's authorization requirements](https://developer.apple.com/documentation/corelocation/requesting-authorization-to-use-location-services)
say location authorization requests fail without the required purpose strings.
Keep the browser target free of those declarations and background location.
Check its staged input and, independently, merged and localized metadata
when an app is available. This is a build check, not a check of existing
system grants, a replacement for the iOS 27 denial, or evidence of a web
API error. No page or UI event work.

### AGC-238d2 — Check the running iPad host before page creation

The metadata test cannot observe a pre-existing app-level grant. The iPad
factory calls MyPHP's read-only native preflight before allocating a view.
Require both a clean running bundle and no current Core Location grant.
Fail closed for unknown authorization. No location updates, permission
requests, injected scripts, coordinates or database records are involved.
The call is on tab creation, not layout or scrolling. It is a snapshot,
not continuous monitoring, and an undecided state is not a website
denial. Keep the 27+ location delegate and the no-external-sites gate.
See WebKit's [authorization path](https://github.com/WebKit/WebKit/blob/main/Source/WebKit/UIProcess/ios/WKGeolocationProviderIOS.mm)
and the Nook/Chromium comparison above.

### AGC-238e1 — Early history refusal is not navigation identity

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/PageSession+Navigation.swift`
distinguishes `.backForward` actions from link rewrites. CEF and WebKit
both expose explicit history commands. The iOS 26 WebKit delegate
`shouldGoToBackForwardListItem` can also reject a script request before
the toolbar briefly reflects its target. In a native probe both the app
and script named exactly the same history item. Use the item only to
narrow the navigation policy, never to grant access by URL or by item
alone. No per-event PHP checks. Keep cross-origin host history disabled
on 26 pending separate attribution. Test Instant Back in the actual window.

### AGC-238e2 — Distinguish a request label from an authorization

The two iPadOS simulators preserve a Foundation request property across
same-origin 302 and 307 hops. The isolated experiment saw neither label
in the server request line or headers. A document assignment to the same
URL was unmarked, but a reload reused the earlier label. It therefore
cannot replace WebKit's navigation identity. Keep this experiment in
MyPHP's test host, outside the browser and its security decisions.

### AGC-238e3 — Bind identical requests to a native start

Nook v1.7.0 `PageSession+Navigation.swift` separates history from URL
rewrites. Chromium iOS `CRWWKNavigationHandler` tracks pending actions
and contexts for started navigations separately. Keep this distinction
in the MyPHP delegate, not PHP or the visible address. The native 26
loopback test does not change the product’s permission boundary.

### AGC-238f — Restore the approved iOS 26 history entry

Keep Nook v1.7.0 and Chromium iOS history command ownership in the
engine. On 26 a real process swap invoked a second item callback after
the app had approved the first action. Only MyPHP sees these callbacks
and the WKNavigation returned to the host. Do not reconstruct history in
PHP, replace the view, or infer a user action from the URL. The adapter
exercises live documents; product URL admission remains separate.

### AGC-238g — Explicit scriptless HTTPS on iOS 26

Nook v1.7.0 `SitePermission.swift` has no per-origin denial that
backports the 27 delegate. Chromium’s content setting to disable site
JavaScript has a native WebKit equivalent: `WKWebpagePreferences.allowsContentJavaScript`.
Require explicit static mode on 26. Keep the permission decision, native
navigation and WebKit isolation separate. A site cannot invoke the
script-only location API in that mode; this is not a location denial
callback. Disclose restrictions and never rely on Google search or
script-heavy pages working without JavaScript. No host evaluation of web input.

### AGC-239 — HTTPS in the shared workspace

Nook v1.7.0 `SearchUtils.swift` normalizes hosts and keywords, while
`SearchManager.swift` also supplies suggestions. Chromium
`components/omnibox/browser/autocomplete_input.cc` separates addresses
from searches. Retain the shared local `NavigationInput` parser, search
provider and tab model, not a second editor or an online suggestion API.
Only after parsing does the iPad factory constrain navigation to public
DNS-shaped HTTPS authorities. Reject IP literals, local suffixes, user
info and custom ports. No fallback to search on policy failure. WebKit
content rules enforce the resource policy natively, not per-request PHP.
They constrain URLs, not DNS resolution, and do not prove LAN isolation.
Do not grant website profiles, CEF hooks, persistence or host evaluation.

### AGC-240 — Review cancelled links without granting popups

Nook v1.7.0 `PageSession+Navigation.swift` warns about scripted
`linkActivated`. Chromium iOS `CRWWKNavigationHandler` distinguishes
a gesture from a link action. Use a non-modal toolbar action and the
shared address editor, not automatic focus or new tabs. One outstanding
offer belongs to the selected tab and its committed document. Navigation
and selection invalidate it. No new database, IPC or opener relationship.

### AGC-241 — Preserve real history and the committed address

Nook v1.7.0 `PageSession+Navigation.swift` updates navigation state at
finish and checks for a real back/forward item before assuming reload can
recover a process. Chromium iOS `CRWWKNavigationHandler` separates
same-document updates and provisional navigation. Keep history native.
On iPad keep the actual fragment, even a literal `#toolbar=0`; that
rewrite belongs only to the CEF PDF viewer. A lost process cannot replay
a pending request. An explicit retry revalidates only the last committed
HTTPS URL and issues a fresh GET, not a form submission. No session disk
writes, PHP history reconstruction, or changes to the desktop path.

### AGC-242a — Bind security and title to the finished document

Nook v1.7.0 `PageSession+Navigation.swift` updates loading state and
title at finish. No equivalent secure-content indicator found there.
Chromium iOS `CRWSSLStatusUpdater` separates certificate and content
state. Use WebKit trust and secure content, not URL parsing or title.
A pending address or lost process has no security assurance. No new
trust override, persistent record or PHP certificate parsing.

### AGC-242b — Keep favicons in the WebKit sandbox

Nook v1.7.0 `FaviconCache.swift` caches by host and port. Chromium
`components/favicon/core/favicon_handler.cc` handles icon candidates
and stale navigation. Use the shared tab image slot and existing native
image decoder but not the desktop cache. MyPHP uses WebKit for network
and raster work. A new commit invalidates old decodes even at the same
URL, and the app only paints a result in the original live tab.

### AGC-239b — A working search on a scriptless view

Nook v1.7.0 `SiteSearch.swift` resolves keyword templates; Chromium's
omnibox separates explicit actions from default search. Keep the shared
parser and the user's engine. A 26.0 search on the standard DuckDuckGo
endpoint led to a refused navigation (102). When the user has selected
DuckDuckGo on a scriptless view, start at its HTML endpoint rather than
relaxing redirect policy. Add `!ddg` to the iPad keyword list *after*
user entries and explain it on New Tab. Never retry an arbitrary search
with a different provider. Only submit on user action. The separate
network check uses fixed synthetic terms, not browser data, and looks
for a real result link rather than a successful page load or a title.

### AGC-243 — Share an explicit temporary website session

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/Profile.swift` owns a
store per login context and an ephemeral private store. Its cookie
relaunch fix cfbe2597 is not needed for our temporary sessions.
Chromium `chrome/browser/profiles/profile.h` separates contexts by
profile and off-the-record identity. Keep a MyPHP ephemeral Session
per BrowserState and profile, not per origin or shared by all windows.
WebKit handles website storage. Only online tabs opt in; offline
fixtures, desktop CEF and per-tab icons stay independent.

### AGC-244 — A disposable private workspace

Nook v1.7.0 `BrowserManager.createIncognitoWindow` creates the private
tree and ephemeral profile **before** presenting a window, then ends its
pages before releasing the store. Chromium `chrome/browser/profiles/profile.h`
also scopes off-the-record data separately. On iPad MyPHP owns a single
window, so present the same `view.php` bound to an independent BrowserState
with a memory-only catalog, session map and tabs. Preserve the regular
views but never show regular rows in the private tree. No second browser
UI or width test. Last close and Close Private Tabs return to the owner;
late events cannot close a replacement. The shared compact stack needed
UI-SPLIT-03 to retain the bottom actions on Back. Existing sidebar and
title styles retained; no touch or screenshot parity claim.

### AGC-245 — Opt-in regular iPad session recovery

Nook v1.7.0 `Packages/NookTabsCore/Sources/NookTabsCore/DeviceState.swift`
keeps window selections by space and prunes incomplete splits. Chromium
`chrome/browser/sessions/session_restore.h` distinguishes startup restore
from an ordinary navigation. Use the shared MyPHP Data session and window
records in a dedicated iPad catalog. Keep spaces and preferences; saving
open ordinary tabs is off on first launch. When enabled, checkpoint up
to twelve admitted HTTPS rows on deactivation and orderly close. Do not
archive closed URLs, replay pending targets, import CEF history or save
WebKit storage. Recheck on read and load only the selected tab or pair.
No platform frame restoration: iPadOS owns geometry. Clearing the setting
removes the saved rows, not secure erasure of SQLite or backups.
A broken catalog is not replaced; show an explicit temporary-mode notice.

### AGC-246 — Keep website file selection inside UIKit

Nook v1.7.0 `PageSession+UIDelegate.swift` forwards the open panel;
`NookiOS/BrowserModel+Seams.swift` still cancels it. Chromium
`chrome/browser/file_select_helper.h` covers chooser cancellation
during teardown. Use WebKit and UIKit, not desktop path callbacks.
Only regular online pages opt in, including lazily restored pages.
No file paths in PHP or website bridge. No policy change for document
POSTs. No claim of camera, private upload or picker UI acceptance.

### AGC-247 — Explicit same-origin file export

Nook v1.7.0 `NookiOS/Downloads.swift` retains a WKDownload delegate
until completion and avoids collisions. Chromium iOS
`download_manager_tab_helper.h` ties a download to its source tab.
Avoid exposing Documents through file sharing. Reuse the link-review
slot, not a second UI or a desktop path prompt. Reject private and
cross-origin offers. MyPHP controls the native transfer, filename,
temporary destination and export sheet. This first step deliberately
excludes automatic attachment responses, blob URLs and resume.

### AGC-248 — Address keyboard traits

Nook v1.7.0 `NookiOS/Chrome/AddressField.swift` and Chromium
`ios/chrome/browser/omnibox/ui/omnibox_text_field_ios.mm` both use
web search, Go, no sentence capitalization and no autocorrection.
Apply the existing MyPHP TextField modifiers to the shared field;
retain its focus, selection, suggestions and submit handler. The
platform still chooses the keyboard and input method. No custom
keyboard, device width test or second editor. Headless editor input
is not physical IME testing.

### AGC-249 — Clear regular website data

Nook v1.7.0 `Nook/Components/Settings/PrivacySettingsView.swift`
clears website stores separately from history. Chromium iOS
`ios/chrome/browser/browsing_data/model/browsing_data_remover_impl.mm`
distinguishes closing tabs from removing cookies. Neither supplies an
embeddable panel for this shell. Warn about both before confirming.
Retire the regular workspace's ephemeral WebKit generations rather than
enumerating cookies or executing page script. Clear selection before
closing pages so a lazy restored URL cannot run during the reset.
Keep the catalog, saved items and settings, checkpoint an empty tab
snapshot and open a local tab. This isn't per-domain deletion.

### AGC-250 — Opt-in named website storage

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/Profile.swift` owns
an identified WebKit store per profile. Chromium iOS
`ios/web/web_state/ui/wk_web_view_configuration_provider.mm` separates
off-the-record views. Keep that work in MyPHP, not PHP cookie copies.
The iPad-only SQLite consent record holds a random namespace and
deletion flag. A new catalog cannot inherit a previous catalog's data.
Explicit enable and disable close regular tabs. Private and memory-only
catalogs never open named sessions. Mark a deletion before yielding to
WebKit; retry a pending deletion before mounting restored URLs. Remove
the namespace only after WebKit completes. No authentication guarantee:
expiry and sign-in requirements remain with the site and OS.

### AGC-251 — Path-free WebKit export receipts

Nook v1.7.0 `NookiOS/Downloads.swift` handles completion and
`Nook/Managers/DownloadManager/DownloadHistoryStore.swift` excludes
private downloads and strips queries. Chromium iOS
`ios/chrome/browser/download/model/download_record.h` tracks file,
state and byte counts. Our Files copies are not app-owned. Keep only
the generated display name, size, source host, timestamps and profile
for completed regular exports. Consume one pending action per tab.
Never store a URL path, query, fragment or destination. Remove database
records without addressing a file. Keep one shared virtualized Library
list, index and cap the SQLite fetch, cache iPad day sections against
history revision, filters, locale and date. No desktop actions on
receipts. Compare hardware scrolling and layout separately.

### AGC-252 — Live WebKit export progress and cancellation

Nook v1.7.0 `NookiOS/Downloads.swift` handles completion only;
`Nook/Managers/DownloadManager/DownloadManager.swift` tracks
WKDownload.progress, coalesces and cancels. Chromium iOS
`ios/chrome/browser/download/ui/download_manager_view_controller.mm`
uses a 24 pt leading icon, 12 pt spacing, 2 pt text spacing and
30 pt close symbol. Use those dimensions in a shared safe-area
inset with a 44 pt touch target. MyPHP's standard spinner and linear
ProgressView replace Chromium's radial indicator. No overlay on
the WebKit surface, no ad hoc timer in PHP or second download list.
A cancel request is not treated as completion. No parity claim.

### AGC-253 — Inspect and remove exact WebKit website groups

Nook v1.7.0 `Nook/Managers/CacheManager/CacheManager.swift`
distinguishes WebKit site groups from hosts. Chromium iOS
`ios/web/browsing_data/browsing_data_removing_util.mm` maps data types
to WebKit and notes cookie removal caveats. List the live store’s own
DNS groups instead of inferring a registrable domain in PHP. Search
a cached snapshot with a virtualized ListView; no database or URL log.
The modal keeps a weak reference to the opening view. Recheck its tab
and reject stale replies on dismissal or workspace changes. The warning
explains related hosts and live rewrites. This is not global opt-out,
nor a way to see a private workspace or another script partition.

### AGC-254 — Document-scoped media prompts

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/PageSession+UIDelegate.swift`
denies hidden readers and checks every requested device. Chromium iOS
`ios/chrome/browser/permissions/model/permissions.mm` separates camera,
microphone and location. Keep the current browser sheet tied to the
opening document, with a separate Block/Ask choice per device. Unlike
a permanent host allowlist, a choice only permits WebKit to prompt.
Default, private, scriptless and unsupported contexts cannot grant.
Revoke when leaving the tab, including split selection. Use public
capture-state events and a Stop control. Real iOS prompts, native
indicators, capture stop and visual parity still require a signed UI.

### AGC-255 — Qualify response policy controls before enabling scripts

Nook v1.7.0 `Packages/NookSettings/Sources/NookSettings/SitePermission.swift`
does not implement per-site geolocation. Chromium iOS
`ios/chrome/browser/permissions/model/geolocation_api_usage_java_script_feature.mm`
instruments page APIs; such instrumentation is not an engine-level
denial. The installed WKUIDelegate header dates the public geolocation
callback to 27. MyPHP’s new loopback probe found no usable response
policy override on 26.0 or 27.2. Therefore no new script capability.

A button handler created by privileged host evaluation ran even on a
scriptless view. A srcdoc test waited for a frame the navigation gate
did not admit. Neither is a page-script test. Instead check the actual
isolated configuration across recovery and private sessions, and load
a fixed local document after reset. Its parser-owned script and click
handler both stayed off on 26 and both ran on 27. Never evaluate
web-provided code or reproduce user clicks from the application.

### AGC-256 — Pause and resume validated exports

Nook v1.7.0 `NookiOS/Downloads.swift` omits desktop resume state;
`Nook/Managers/DownloadManager/DownloadManager.swift` handles cancel
and failure. Chromium `components/download/internal/common/download_item_impl.cc`
distinguishes paused and resumable actions. Reuse MyPHP Page controls
and status; only expose Pause on native eligibility, Resume on Paused.
The existing bottom inset uses 30 pt SF Symbols with 44 pt targets, not
a second list. No PHP file copying. Simulated stale host actions and
headless controls passed; no claim of physical or visual parity.

### AGC-257 — Bound large exports across isolated pages

Nook v1.7.0 `NookiOS/Downloads.swift` writes into exposed Documents;
keep explicit Files export instead. Chromium
`components/download/internal/common/download_file_impl.cc` writes
incrementally and handles write failures. Keep payload I/O in WebKit
and native code. The shared progress and SQLite receipt model already
use integer bytes. Verify display at 128/256 MiB and reopen the 256 MiB
receipt without a path; no separate iPad model or UI. The process limit
covers declared payloads, not physical free space or provider copies.

### AGC-258 — Defer export while the scene is inactive

Nook v1.7.0 `NookiOS/Downloads.swift` writes directly to Documents
without a deferred Files decision. Chromium iOS
`ios/web/download/download_task_impl.mm` tracks resign during a transfer.
Use the UIKit `beginBackgroundTaskWithName:expirationHandler:` pair
only for finite completion. Keep the transfer in the original WebKit
store. A separate persistent URLSession would not inherit isolated site
state or the same page lifecycle. The existing workspace save handler
neither records partial files nor restores transfer tokens. Simulated
scene changes do not prove an OS grant or real Files interaction.

### AGC-259 — Opt in to a one-shot download checkpoint

Nook v1.7.0 `NookiOS/Downloads.swift` and the desktop
`DownloadManager.swift` failure handlers omit resume data. Chromium
`components/download/internal/common/download_item_impl.cc` distinguishes
user continuation from restart. Use an explicit one-slot checkpoint with
a replacement warning, only when Keep website data is enabled. A new
approved link is required, not restoration of a transfer ID. No new
SQLite rows, URLs or credentials. A deferred outcome is not a receipt.

The regular split's floating Actions accessory covered the bottom inset:
headless `pressTarget` returned null for all three controls. Use a
shared top inset below the toolbar, with no new device breakpoint.
Verified Resume later / Resume / Cancel hit targets and alert cancellation
at 1032×1376 and 480×800. No device or pixel-parity claim.

### AGC-260 — Request continued execution for approved large WebKit bodies

Nook v1.7.0 `NookiOS/Downloads.swift` has no continued task.
Chromium iOS `ios/web/download/download_native_task_bridge.mm` keeps
native download ownership and `download_task_impl.mm` tracks resign.
Use an explicit app-only BackgroundTasks prefix for approved large
responses; signed OS admission is not implied by the plist. The
system task contains app name and size only. WebKit keeps the profile,
trust, destination and redirect policies; no second network stack.
The negative plist test now explicitly replaces the processing list
with processing plus location rather than using PHP array union.

### AGC-261 — Verify form sign-in and session retirement

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/Profile.swift` and
`BrowserConfig.swift` bind a profile store to a session. Chromium iOS
`ios/web/navigation/crw_wk_navigation_handler.mm` distinguishes forms
and reposts. Keep credentials and POST bodies in WebKit. A local account
test checks a failed login, exact successful POST, 303, cross-tab
recognition, isolated store, logout and denial before a foreign POST.
The product fixture separately verifies that a Secure HttpOnly session
only exposes its group and presence; removal requires a confirmed group.
The original strict array comparison depended on dictionary key order.
No app-side credentials, production transport changes or real accounts.

### AGC-262 — Require consent before iOS POST resubmission

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/PageSession+Navigation.swift`
has an asynchronous navigation gate but no dedicated repost warning.
Chromium `ios/web/navigation/crw_wk_navigation_handler.mm` and
`ios/chrome/browser/web/model/repost_form_tab_helper.mm` distinguish
repost from submission and dismiss outstanding decisions. Configure
MyPHP’s native iOS warning on regular and private browsing pages. The
PHP factory supplies localized text, never captures or replays POST
bodies. Both OS versions reproduced duplicate delivery on reload
before the fix. Native actions and counts verified; presentation and
response simulated, not a visual or physical confirmation.

### AGC-263 — Verify native picker wiring and multipart forms

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/PageSession+UIDelegate.swift`
forwards multiple and directory flags. Chromium iOS
`ios/web/web_state/ui/crw_wk_ui_handler.mm` checks custom panel
eligibility. Preserve explicit regular main-frame opt-in, no folders.
WebKit already serializes multipart bodies, not PHP. Verify production
picker configuration and server-decoded payloads in the native probe.
The online product fixture additionally checks both restored split
panes and the lazily mounted regular tab. Picker responses remain
synthetic. Correct the old README's overly broad POST limitation.

### AGC-264 — Respect WebKit document opacity

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/PageSession.swift`
enables page backgrounds; `Platform.swift` maps this to UIKit opacity.
Chromium iOS `ios/web/web_state/ui/crw_web_controller.mm` observes
WebKit's under-page color. Keep WebKit in charge instead of styling a
single fixture. Both simulator bundles were installed with the same
ad hoc signed executable. The new tab's accessibility tree included
the instructions even when both screens were black. Recheck actual
window screenshots and assert the live view's opacity in the online
Embed fixture. No claim of visual parity or device signing.

### AGC-265 — Installed iPad workspace interaction

Nook v1.7.0 `NookiOS/RootView+iPad.swift` uses a balanced split with
a tab list. Chromium's `ios/chrome/browser/omnibox/ui/omnibox_text_field_ios.mm`
pairs web search input with Go. Test the existing shared UI with an
independent simulator-only XCTest target. It launches the installed
app, not a test replacement, and waits for UI states rather than
sleeping through rotation. The initial probe looked for a heading as
static text; the title belongs to the container. Check the actual
paragraph in the web view instead. Check Go is hittable before taking
the keyboard screenshot because the keyboard can still be animating.
This test does not exercise a physical keyboard, IME composition,
multitasking window resizing or a live third-party account.

### AGC-266 — Keep iOS controls above embedded pages

Nook v1.7.0 `NookiOS/RootView+iPad.swift` separates the sidebar bar
from the WebView detail. Chromium `ios/chrome/browser/browser_view/ui_bundled/browser_view_controller.mm`
orders web content, toolbar and contextual chrome as sibling views.
Keep MyPHP's adaptive accessory position rather than duplicate the
sidebar layout. The framework restores native layer and input order.
Tap the suggestion's right edge inside the WebView frame and verify a
real document link works after dismissal. The previous assertion that
a link vanished was invalid: IANA includes it on both pages.

### AGC-267 — Actions inside the installed touch window

Nook v1.7.0 `NookiOS/Chrome/BottomBar.swift` routes button actions to
the active browser presentation. Chromium iOS
`ios/chrome/browser/popup_menu/coordinator/popup_menu_coordinator.mm`
anchors the tools popover to its button. MyPHP's touch runtime already
knows how to place an anchored in-window panel; keep the shared PHP
menu and binding, with no browser-specific window. Test a tap outside,
reopening, private entry and exit, and a dismissal over a live IANA
link before following it. An initially reused XCTest runner executed
the earlier test; use fresh derived data and check individual events.
No native popover arrow or visual parity claim.

### AGC-268 — Exercise the installed website-data sheets

Retain the AGC-253 WebKit group model (Nook v1.7.0 `CacheManager.swift`,
Chromium iOS `browsing_data_removing_util.mm`). Use a disposable
preview, a synthetic HttpOnly cookie set by the public HTTPBingo HTTPS
endpoint, and the real Actions menu. Inspect the group, cancel, remove,
reopen and refresh. Verify the empty state, not merely the absence of
a row during the asynchronous refresh. The full-clear cancellation
must leave the document intact; confirmation replaces it with a local
new tab. This is not evidence of an OS-wide data wipe.

### AGC-269 — Retire stale media choices on scene resignation

Following the per-device gate in Nook v1.7.0 `PageSession+UIDelegate.swift`
and Chromium iOS `permissions.mm` (AGC-254), the displayed choice is
a snapshot for one native document. MyPHP resets the permission token
in `sceneDidEnterBackground:`. After Home the open sheet could still
display Ask. Retire the UI snapshot when the app resigns active, even
without tab persistence. Reopening reads the actual browser policy.
This is not an OS permission change. The installed test only changes
the browser's prompt preference on example.com; it never grants media.

### AGC-270 — Keep split toolbar controls separately addressable

Nook v1.7.0 `WebsiteView.swift` keeps the split divider independent of
the two page views. Keep the AGC-236 Chromium `MultiContentsView`
minimum-size policy and the existing toolbar dimensions. A tap gesture
on the entire toolbar instead combined its children into a single
accessibility button. Place the pane-selection gesture on a transparent
sibling behind the buttons. Verify two separate Close actions in the
headless accessibility tree and drive the installed split with two live
sites. Measure the gap from the native frames rather than assuming an
iPad width. This concerns browser panes, not Stage Manager.

### AGC-271 — Commit the full split drag at lift

Nook v1.7.0 `WebsiteView.swift` applies the final pointer position in
`SplitDividerView.mouseUp`. Keep AGC-236's pane constraints, consistent
with Chromium's `MultiContentsView`, and let MyPHP deliver the correct
final touch translation. No timer or app-specific pointer tracking.
Derive the divider from the two live WebViews, drag by 100pt and assert
the displacement to within 3pt. A round trip through landscape must
preserve the ratio to .015 and the returned width to 2pt.

### AGC-272 — Wait for asynchronous Files export presentation

Nook v1.7.0 `NookiOS/Downloads.swift` keeps the native transfer alive;
Chromium iOS `download_manager_tab_helper.h` treats the source tab as
owner. Keep AGC-247's confirmation and strict response policy. Installed
tests use Selenium's public `downloads/download.html` fixture. The
original check could pass while UIKit displayed an error. The provider
reported a missing file; instrumentation showed `present` returned
before remote attachment and the failure deleted staging. Check a
disposable local Files provider and a path-free SQLite receipt, not
the appearance of the underlying web page. No cloud writes.

### AGC-273 — Keep the open panel reply through Files presentation

Nook v1.7.0 `PageSession+UIDelegate.swift` and Chromium iOS
`crw_wk_ui_handler.mm` preserve the selection callback. Keep AGC-246
main-frame restrictions. Use the 14-byte public text exported in
AGC-272 on a disposable simulator. Select it only from local storage,
check its name and size, and observe WebKit's input value. Selecting
a file gives the site access; never use user files or submit the form.
The native suite independently checks POST bytes and late replies.

### AGC-274 — Relaunch an installed pair

Nook v1.7.0 `DeviceState.swift` owns per-space window selection;
Chromium `session_restore.h` distinguishes restoration from a fresh
navigation. Keep the existing opt-in checkpoint. The simulator test
switches the actual preference, loads two independent HTTPS documents,
presses Home, waits for the scene state, terminates the preview process
and launches again. Verify both web documents and frames, not just the
sidebar. Switch off and repeat to ensure no hidden recovery. Do not
conflate this with website data or a terminated background transfer.

### AGC-275 — Qualify a live download across a short background transition

Keep the AGC-258/260 WebKit lifetime from Nook v1.7.0
`NookiOS/Downloads.swift` and Chromium iOS `download_task_impl.mm`.
Only in the opt-in large-transfer target, select the OVH public 100 MiB
test row by its byte label and aligned link. Wait for Pause (a real
resumable body), press Home, verify the app enters the background,
reactivate and cancel the destination in Files. The system log on both
iPads shows submission followed by scheduler error 1 (unavailable)
and creation/end of the short UIKit task. In one 27.2 run, between
WebKit's background and foreground notifications, the staged size
grew from 3,670,435 to 4,735,117 bytes. Completion at 104,857,600 bytes
and cancellation of the picker do not prove continued-task admission,
suspension survival, completion while away or process restart.

### AGC-276 — Observe the actual WebKit site prompt

Nook v1.7.0 `PageSession+UIDelegate.swift` evaluates each requested
kind. Chromium iOS `permissions.mm` distinguishes device decisions.
In addition to AGC-269's UI state checks, run the WebRTC project's
public video and volume examples on 27.x. Select Ask for only the
requested kind, check the WebKit alert's origin and kind, and press
only Don't Allow. Camera refusal is visible to the page as
`NotAllowedError`. The volume sample logs errors rather than displaying
them. This is not an app-level privacy grant or proof of hardware
capture. AVFoundation discovery on both simulators found a default
audio device but no video device; no recording was started.

### AGC-277 — Verify public page scripts without a privileged evaluator

Rechecked Nook v1.7.0 `SitePermission.swift`, Chromium iOS's
`geolocation_api_usage_java_script_feature.mm` and Apple's
[WKUIDelegate geolocation callback](https://developer.apple.com/documentation/webkit/wkuidelegate/webview(_:requestgeolocationpermissionfor:initiatedbyframe:decisionhandler:)).
The public selector starts at iPadOS 27. The 27.3 SDK's Swift interface
for `WebPage.DeviceSensorAuthorization.Permission` includes orientation
and motion and media capture only, not geolocation. No replacement for
the negative AGC-255 results. Keep the 26 policy unchanged. Exercise
the same two page-authored synchronous handlers on Selenium's HTTPS
test page. Check the positive old and new title and DOM text, without
host evaluation, a location request or changes to system grants.

### AGC-278 — Exercise address selection, paste and Chinese composition

Keep the AGC-248 Nook v1.7.0 `NookiOS/Chrome/AddressField.swift` and
Chromium iOS `omnibox_text_field_ios.mm` focus/submit model. UIKit owns
preedit and the edit menu. Exercise actual selection and paste over a
different word, verify the full editor value before Go, and require
keyboard dismissal and the destination. Independently tap the eight
Pinyin keys and a candidate without submitting any query. The headless
path replaces a marked suffix, not just an already composed string.

### AGC-279 — Keep compact Back clear of floating iPad controls

Nook v1.7.0 `NookiOS/RootView+iPad.swift` leaves adaptation to the
system split. Chromium's iOS browser view controller uses UIKit
layout, not CEF desktop chrome. Our custom Metal toolbar was drawn
under the traffic lights, despite a passing Back tap. Follow UIKit's
[window controls](https://developer.apple.com/videos/play/wwdc2025/208/)
and public `UIViewLayoutRegion` rather than introducing breakpoints.
MyPHP UI-INSETS-01 supplies the top inset. Exercise the real system
corner handle, not just portrait/landscape. Restrict the test to a
dedicated full-size window and restore its width in a finally block.

### AGC-280 — Exercise WebKit text selection, pinch and explicit history

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/PageSession.swift`
enables navigation gestures and preview on its desktop web view.
Chromium iOS routes link actions via its browser context menu.
Do not import either policy into isolated WKWebView: leave link
previews off and keep the explicit host history ticket. A held link
must stay on this document. Use WebKit's own text selection and pinch,
not PHP gesture recognition above the page. Check visible text growth
rather than inferring zoom from the test driver accepting two touches.

### AGC-281 — Verify native find highlights and traversal on a live page

Recheck the Nook v1.7.0 `FindManager.swift` show/next/previous/hide
lifecycle and Chromium iOS `find_in_page_manager_impl.mm` described
above. Test the existing UIKit search path, not a substituted DOM or
an injected script. Read the live count and require the same total
after Next. Compare screenshots for active emphasis, not just the
counter. Closing must also dismiss input and retain the document.

### AGC-282 — Use native application prompts for the shared saved-site lifecycle

Nook v1.7.0 `NookiOS/Chrome/FavoritesGrid.swift` attaches actions to
a stable item in `TabContextMenu.swift`. Chromium's bookmarks model
separates persistent entries from WebContents. AGC already stores
favorites by profile and pins by space in MyPHP Data, independently
of optional browser sessions. Use the existing desktop commands;
resolve the missing application prompt in MyPHP, not a page bridge
or an iPad-only editor. Disposable catalog only. Close the process to
distinguish an unloaded item from a still-running web page. Changing
the URL through Edit Pinned Page requires a nested touch menu: it
was disabled and needs separate qualification.

### AGC-282b — Reach saved URL validation through a nested touch menu

Continue AGC-282's Nook `TabContextMenu.swift` editHomeURL and
Chromium bookmark-editor reference. Keep the desktop menu definition
and URL checker. MyPHP UI-MENU-01 dispatches the actual leaf instead
of disabling its parent. Require a validation message AND disabled OK
after an invalid suffix. Cancel before removing the test item. No
need to send the invalid URL to WebKit.

### AGC-283 — Wire Library to session-only iPad visits

Nook v1.7.0 `SidebarMenuHistoryTab.swift` queries a page at a time,
opens in the current tab and removes an entry. Chromium separates
HistoryService from navigation state and excludes off-the-record
contexts. Preserve AGC's stricter iPad no-disk default: the normal
profile catalog owns one separate in-memory MyPHP Data context for
visits. Only admitted WebKit main-document commits count. Exclude
blank, pending, rejected and private loads. Keep at most 200 per
profile. Full committed URLs can include sensitive queries and
fragments. Clear History does not clear WebKit's own stack, tabs,
opt-in restoration or website data. Desktop storage is unchanged.
Use indexed profile/URL lookup and sorted overflow fetch, bump
revision on revisits and cache the latest iPad query/grouping against
state, revision, filters and clock. No iPad row hover mutations. On 27.2 the original gesture row opened the context menu on two plain taps. Use separate Open and Actions controls on touch, as in the Chromium history list.

### AGC-284 — Reorder Spaces without moving tabs and expose touch actions

Nook v1.7.0 `NookiOS/BrowserModel+TabActions.swift` exposes creation
and deletion. `TabTree+Changes.swift` and `TabTreeTests.swift` keep a
Space's identity when moving it. Chromium tab-group ordering does not
give CEF or WKWebView ownership of AGC's profile-linked Spaces.
Use the shared heading menu, permanently exposed for touch rather
than hover. Move to the selected destination's original position,
not into the destination. Reject stale and private operations. This
is a small, explicit catalog write, not a rendering or native engine
task. Save positions together, then publish the shared order; never
rewrite tab owners or swap profiles. This is not drag reordering.

### AGC-285 — Route active iPad workspace commands through the responder chain

Nook v1.7.0 `KeyboardShortcutManager.swift` routes tab, address,
reload and find commands to the selected window. Chromium iOS uses
responder-chain keyboard commands. Let UIKit resolve conflicts; the
shared workspace declares handlers only for the preview, not CEF's
existing menu accelerators. Use the same state actions, current tab
IDs and tab limits. Do not give web content an application bridge.
MyPHP IOS-KEY-01 forwards registered Command letters, not global keys.
Use a plain synthesized keyboard letter with a verified field value
before the five commands. Verify reload by first removing its visit,
not by observing a title that was already present. Immediate cold-start
key synthesis on 26 sometimes produced no UIKit action even though
all five commands were registered. Neither changing the controller
registration nor forcing first responder proved a fix. No automatic
retry, keyboard simulation in the app or hardware claim.

### AGC-286 — Exercise public documents and a same-origin GET form

Revisit Nook v1.7.0 `Profile.swift` and `PageSession+UIDelegate.swift`
and Chromium iOS `crw_wk_navigation_handler.mm` (AGC-261/263).
Leave forms to WebKit. Exercise four independent HTTPS documents,
each in a new tab, checking page content as well as tab chrome.
Review screenshots separately; a passing accessibility check alone
does not establish readability. Selenium's public Web form fixture
receives only synthetic text via GET. Never use an account, file or
credential here. Keep the POST, login, cookie and repost checks on the
isolated loopback pair. Not a third-party login, SPA or OAuth claim.

### AGC-287 — Measure tab cycling and verify native teardown at capacity

Nook v1.7.0 `NookiOS/MemoryPressure.swift` discards nonvisible pages
in response to pressure. Chromium's tab lifecycle distinguishes active
pages and discard eligibility. Do not infer safe disposal of a form,
media session, download or split sibling from a WebView count. Keep
AGC's 12-tab limit. Test repeated Home/foreground and close-to-one in a
single installed process. Measure only the app via XCTMemoryMetric,
not WebContent, total system footprint or real hardware. Do not treat
an XCTest warm-up as a measured sample.

Separately exercise two bursts of twelve bundled documents in Embed.
The initial per-view offline store probe missed its five-second batch
deadline on 26. Match the installed factory's shared ephemeral session;
a per-view store stress result remains unresolved. Await each distinct
completion, reject a thirteenth open and check all PHP weak references
after unwinding. On 27, the idle-only host originally sampled just 12
despite 24 completions. MyPHP IOS-WK-57 takes an additional weak sample
before each teardown and requires 12 then 24 unique identities, without
changing WebKit policy or extending the host's timeout.

### AGC-288 — Keep the Arc workspace dock in its sidebar

Developer clarification: the current AGC macOS workspace and its Arc
measurements supersede the visual priority of M2.1 / M2.2b. Preserve
the Favorite tiles (AGC-126), split geometry, states and grip (133–160),
Create popover (187) and saved-item menus (182–191). Use Nook for
behavior and lifecycle, not to roll these measurements back. There is
no new Arc screenshot here, so no claim of pixel parity.

Nook v1.7.0 d4cc502a `Navigation/Sidebar/SidebarBottomBar.swift`
keeps actions beside the centered space switcher. Chromium iOS
`toolbar/ui/vertical_sidebar_view_controller.mm` owns actions in its
column, but has no equivalent AGC Library / Spaces / Create group.
Use our existing dock, not a port of either toolbar. The generic
`bottomAccessory` floats over regular touch detail, placing buttons
on the webpage and split pane. On touch use the sidebar's bottom
safe-area inset instead. Its list, not the document, reserves the
space. Keep the desktop accessory and the 15 pt symbols, 30 pt button
visuals, 32 pt bar and 8 pt side insets. The split still owns the
visibility animation and compact stack. No new resize observer,
page or native work.

### AGC-289 — Give sidebar actions and Spaces independent touch targets

As in AGC-288, compare AGC desktop's Library hint and Arc Create
button with Nook `SidebarBottomBar.swift` (v1.7.0) and Chromium iOS
`vertical_sidebar_view_controller.mm`. Enlarge only the touch labels
to the UIKit 44 pt target. Preserve both 15 pt end symbols and the
6–8 pt animated dots; reserve equal 46 pt gutters. Use the existing
horizontal scroll path when full-size targets cannot fit, not smaller
dots with overlapping hit regions. Do not change desktop measurements.
Hit-test the center and opposite corners, not just a label: the Space
heading exposes the same name.

### AGC-290 — Make the sidebar address legible on tinted Spaces

Nook v1.7.0 `NookiOS/Chrome/AddressField.swift` and
`Nook/Components/Sidebar/URLBarView.swift` separate idle presentation
from full URL editing. Chromium iOS `omnibox/ui/omnibox_text_field_ios.mm`
separates placeholder, trait colors and edit font. Preserve the AGC
desktop 36 pt field and 12 pt medium text, 12 pt radius and host-first
truncation. Use the same binding, URL identity and Go behavior on iPad.
On touch, use a 44 pt hit region, 15 pt medium text both before and
during editing, a 14 pt search symbol and primary ink at 82% instead
of a fixed gray for secondary elements. Keep the host fully emphasized.
Use the same height for drop tracking. No title, TLS, command palette,
input method or page lifecycle change.

### AGC-291 — Separate Create groups with inset rules

Keep the AGC-187 Arc Create menu, order, glyphs and 40 pt rows.
Nook v1.7.0 `SidebarBottomBar.swift` also separates creation groups;
Chromium iOS `popup_menu/coordinator/popup_menu_coordinator.mm` has
its own overflow actions, not this menu. Applying spacing directly
to a divider's box painted the gap. Give the iPad group its padding
on a stack around the native rule, not a custom drawing or global
change to MyPHP's box model. Keep desktop's presentation unchanged.

### AGC-292 — Let WebKit honor dark appearance in the bundled new tab

Nook v1.7.0 `NookiOS/RootView+iPad.swift` distinguishes an empty
detail from an active WKWebView, while Chromium's iOS
`ntp/ui/new_tab_page_view_controller.mm` adapts its own background to
the interface style. Neither owns our in-engine policy notice. Only
the existing bundled browsing document opts into WebKit's native
light and dark canvas/ink using color-scheme metadata. Keep the
opaque view, default-src 'none', policy text and both script modes.
No remote page restyling, script, extra native view or theme query.

Compare the signed macOS saved fixture's own first Metal frame
before (db3cce4) and after the workspace changes (2f10ac4) at 2×.
Both 2400×1440 PNGs have SHA-256
`f46ab4079545fca276d9f4337a37a1a207f4a4ef3a0fd37190f61e13702cde02`.
This comparison covers the empty desktop shell only. An earlier
attempt to compare subsequent popover frames first returned a stale
image and then timed out waiting for redraws: the probe window
reported occluded. Those frames are not evidence. No claim about
pixel parity with Arc itself or every desktop state.

### AGC-293 — Replace the instruction page with a native command entry

Keep the centered Arc command entry (AGC-125), not an instruction
document. Nook v1.7.0 `NookiOS/RootView+iPad.swift` separates an empty
detail from a live page. Chromium iOS `ntp/ui/new_tab_page_view_controller.mm`
hands a search affordance off to the real omnibox. Here the native
button hands off to `openCommandBar` and its existing editor, not a
second text field. No keyboard until tapped. The selected blank tab
and its existing WebKit session remain allocated for same-tab submit,
close, Back, capacity and split identity. An inactive split start
chooses its own pane before editing. While the editor is visible or
navigation pending, draw only the workspace behind it. Do not cover
errors, blocked pages, live websites or the offline fixture. The local
policy document stays isolated underneath; expose the storage state,
private mode and script restriction on the native surface. No new WebKit
API, FFI, database query or Mac path.

### AGC-294 — Make the first Favorite a touch action

AGC-126's measured Favorite tiles remain the visual baseline.
Nook v1.7.0 `PinnedGrid.swift` uses an empty drop zone;
`NookiOS/Chrome/FavoritesGrid.swift` omits an empty grid. Chromium iOS
`bookmarks/ui_bundled/bookmark_mediator.mm` bookmarks a URL and title.
On touch with no Favorites, reserve no placeholder for a blank tab.
Offer an explicit first save on a committed regular HTTPS tab; don't
turn a pending URL, pin, private tab or error into a saved record.
Recheck the selected tab and URL on dispatch; use the existing saved
item lifecycle and keep drag targets and context menus. No store scan
on pointer motion or separate saved model.

### AGC-295 — Group secondary web commands on a compact stack

Nook v1.7.0 `NookiOS/Chrome/BottomBar.swift` condenses actions instead
of squeezing the address field. Chromium iOS
`toolbar/ui/toolbar_view_controller.mm` updates visibility with the
toolbar environment. Use MyPHP's own `Context::tabsPlacement()` at
render time, the same decision NavigationSplitView uses. No screen
width test, orientation preference or extra stack. A small declarative
command group presents the same buttons inline or in a native More
menu. Use titles and systemImage rather than a label-only button:
inline buttons and menu items must both have names. Keep the system
Back separate from web Back. Address, close, link review and capture
stop remain outside the overflow; never hide an active permission or
use the browser's back history to pop the stack.

### AGC-296 — Clarify selected and pinned rows on touch

Use the native tagged sidebar, not a second list. Nook v1.7.0
`NookiOS/Chrome/TabSheetRows.swift` consumes the shared outline.
Chromium iOS `tab_grid/grid/grid_cell.mm` treats selection, favicon
and hit target separately. Keep the AGC desktop typography, pin
behavior, custom titles and Arc split pair. Touch regular and pinned
labels use 15 pt medium, 15 pt semibold when selected, in 44 pt rows.
Keep the native selected fill. Use primary ink, 78% on a dormant pin;
real icons win over document, pin and globe fallbacks. Localize the
browser's blank title without translating a website named New Tab.
No new row gesture, hover invalidation, canvas or model scan.

### AGC-297 — Match the active iPad Space appearance and animate its mark

Nook v1.7.0 `SpaceThemeBackground.swift` couples appearance to the
material; `SpacesListItem.swift` distinguishes a selected mark from
the hit area. Chromium iOS `ntp/ui/new_tab_page_view_controller.mm`
updates background and palette with interface style. AGC's custom
Space used to recolor just the gradient. In the single iPad scene,
let the active Space alone set `preferredColorScheme`; restore system
traits for private, reset and unthemed Spaces. A library preview column
cannot override that scene. UIKit views, including WebKit, may see
that appearance normally. No OS preference mutation, script, forced
website styles or change to desktop appearance. Keep the theme panel's
dismissal shield behind touch controls instead of merging them into one
accessibility button. Reuse MyPHP's animation clock and Reduce Motion:
scale the Space mark inside the fixed 44 pt button over 180 ms, preserve
the split's own 250 ms sidebar transition. No timer, page copy or PHP
per-frame store mutation.

The signed saved fixture's 2400×1440 empty macOS first frame matches
the pre-round 2f10ac4 baseline recorded in AGC-292 byte for byte.
Later desktop states and hardware refresh rate aren't measured here.

### AGC-298 — Reveal the selected Space without taking over strip gestures

Nook v1.7.0 `Navigation/Sidebar/SidebarBottomBar.swift` keeps fixed
end controls; `Packages/NookUI/Sources/NookUI/Spaces/SpacesList.swift`
gives overflowing marks a horizontal scroll view. Chromium iOS
`tab_switcher/tab_strip/ui/tab_strip_view_controller.swift` checks
whether selection needs revealing after insertion, movement and
layout. There is no CEF workspace strip. Preserve 2aae72c desktop
sizing and iPad's 44 pt targets. Center complete slots on overflow,
reveal the current stable `Each` ID on appearance and when the ID,
position, count or available slots change. Do not recenter on each
frame or resort the model. No page replacement, per-frame query,
new rendering path or app gesture recognizer.

MyPHP UI-SCROLL-01 (`a8343894`) enables the SwiftUI-style reader to
reveal a built horizontal item with minimum displacement. The split's
row swipe handler no longer intercepts the fixed touch inset. An
attempt with reveal alone changed selection on drag. The test checks
the active heading separately from its identically named dock item,
then checks a native start action, not a nonexistent blank WebView.

### AGC-299 — Isolate the first Command-L from normal shortcut use

Use Nook v1.7.0 `KeyboardShortcutManager.swift`'s active-window
boundary and Chromium iOS `browser_view/ui_bundled/key_commands_provider.mm`'s
distinction between focus and keyboard visibility as in AGC-285.
Measure one Command-L immediately after the native start action is
hittable, before typing or tapping. Record both the keyboard and the
start button. The host can expose a text view even on an untouched
start surface. On a miss, a tap on that same start surface is a
separate control, not a successful command. Type a fixed value to
verify entry and terminate without submitting it. Keep this failing
diagnostic opt-in and separate from the normal shortcut path. Do
not take first responder from a website, retry commands, intercept
system shortcuts or infer physical keyboard behavior from XCTest.

### AGC-300 — Keep tab titles scrollable in short windows

Nook v1.7.0 `SpaceView.swift` separates the source and destination
of a dragged row; `NookDragSessionManager.swift` tracks that session
independently of ordinary scrolling. Chromium iOS
`tab_switcher/tab_strip/ui/tab_strip_view_controller.swift` also
separates dragging a tab from dragging the scroll view. Neither
supplies AGC's sidebar. On iPad, use a 44 pt trailing grip on
ordinary and pinned tab labels, leaving the title for scrolling,
tap and long-press. Preserve the whole-row desktop gesture, hover
actions and Arc geometry at bcc3b6f. No timers or per-row pointer
state for touch. Keep the same source list and 12-tab WebKit cap.

A second problem appeared between rows: the source list's wheel
handler took the gesture as a control and clicked the release row.
MyPHP UI-SCROLL-02 lets those gaps pan too. Exercise both origins in
a vertically shortened iPad window, leaving the selected page and
dock fixed, then tap the original HTTPS tab. This does not establish
drop placement, auto-scroll while dragging or folder gestures.

### AGC-301 — Commit touch reorders using the grip translation

In Nook v1.7.0 `SpaceView.swift` the stable dragged ID and drop
position survive a changing preview. Chromium iOS
`tab_strip_view_controller.swift` tracks the dragged item independently
from the selected tab. The touch grip now captures the displayed keys
once and rechecks them at lift. Use the final gesture translation
rather than a cleared hover coordinate; pitch is 44+2 pt, not the
desktop 38 pt. Move the preview in constant work without repeatedly
fetching the outline. Do not expand empty desktop drop zones above a
touch drag. Reuse the existing full-outline mapping, commit, ordering
and persistence paths. Reject a changed order, stale lift and lateral
drops outside the sidebar. Desktop drag zones and hover stay as at
0c8e571. This verifies plain adjacent rows within a section, not
arbitrary mixed heights, cross-section transfers or edge auto-scroll.

### AGC-302 — Reorder Favorite tiles without changing their kind

Nook v1.7.0 `FavoritesGrid.swift` appends a pin, while
`FavoriteDropPreview.swift` models a single moving item. Chromium iOS
`bookmarks/ui_bundled/home/bookmarks_home_view_controller.mm`
separates URL drops from editable row moves. Here a finger on an
existing tile reorders the grid only. The desktop cross-section
resolver was converting a horizontal touch into a Pin at lift. Use
the grid's actual column pitch and 48 + 8 pt vertical pitch, deriving
the target from gesture translation. Retain the IDs from drag start,
show one preview, suppress touch hover updates, and write positions
only after an in-bounds release with unchanged active profile items.
Keep long press menus; never turn a missed grid drop into a website,
split or Pin. Preserve 4a2edd6 desktop behavior. No new table or
native renderer. Large overflowing grids and device input remain open.

### AGC-303 — Open restored Favorites and pins in isolated WebKit

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/TabsController.swift`
distinguishes live pages from a pin's home and clears `openPages`
at quit. Chromium iOS `bookmarks_home_view_controller.mm` resolves
the bookmarked node before opening a URL. AGC's existing open path
called desktop-only `addTab`, so restoring a tile did not mean it
could navigate. Leave that guard in place. Reuse a live saved tab;
otherwise validate membership and the saved home itself, require
the isolated browsing capability and apply `WebKitPreview::destination`
before allocating. Use the normal bounded tab factory with the saved
ID already attached, the current profile session and `navigateTab`.
A saved copy starts at home as an ordinary tab. No CEF back list,
new network permission, bridge, script or storage exception. Retain
the previous active tab when a saved tag is rejected. The regular
session continues omitting saved rows; startup does not fetch them.

### AGC-304 — Verify touch ownership across the WebKit boundary

Nook v1.7.0 `PlatformPageView+iOS.swift` delegates paging to
UIPageViewController. Chromium iOS `browser_view_controller.mm`
distinguishes side-swipe coordination from content-area gestures.
For the AGC split, keep UIKit hit testing and the original scroll
owner rather than inventing a page-wide pan recognizer. In a short
floating window, load IANA's reserved-domains document and fill the
same window to 12 tabs. Pan from a point inside the native page to
the sidebar and then from a title in the sidebar to the page. Check
both coordinate deltas and explicit history traversal, not just the
presence of an accessibility element. No implicit history gesture.

### AGC-305 — Verify each tab count during repeated foreground cycles

Repeat AGC-287 after the touch changes. As Nook v1.7.0
`NookiOS/MemoryPressure.swift` distinguishes visible pages from
eviction candidates and Chromium iOS `web_state_list.h` distinguishes
active state from a close, verify the original HTTPS body and live
tab capacity rather than counting close gestures. Check the change
in blank-row count against the initial baseline after every gesture,
with an event predicate if not yet reflected; confirm foreground
state and that the Close button accepts input. A synthesized 120 ms
press exercises a normal touch, not a retry or an app delay. Repeated
minimum-duration taps on 27.2 missed a close after Home; keep that
separate failure open. Compare only the application process. Native
Embed lifetime checks run after the GUI run to avoid interference;
no engine changes, eviction policy or broader memory claim.

### AGC-306 — Preserve rapid Close actions after Home

Nook v1.7.0 `TabsController+Intents.swift` closes a specific item and moves
selection, as Chromium iOS `web_state_list.mm` resolves the next active
index for a close. Retain the original ID and delayed action. Instrumented
27.2 builds showed touchesBegan then touchesCancelled (no release, click or
second close); shifting Close left did not help. A cancelling UITapGestureRecognizer
started on the second touch. A broad veto was for diagnosis only. MyPHP
`e3954f9f` uses UIView.gestureRecognizerShouldBegin to reserve repeated taps
inside an enabled toolbar button. No retries, closures on touch-down, private
selectors, or app-specific timers. Keep the old count check with plain taps.

### AGC-307 — Restore icons for explicitly saved WebKit sites

AGC-242b used per-view images only. Unlike Nook v1.7.0
`NookWeb/FaviconCache.swift`, do not share a disk cache by host.
Chromium `components/favicon/core/favicon_handler.cc` discards stale
candidates. Retain WebKit's isolated 32 px raster by weak image identity
in the regular iPad workspace. No new HTTP client or page script. Match
the committed document, ownership and current decode generation. Use
the existing saved-record PNG on explicit Favorite/Pin or when the
matching callback arrives after saving. Never refresh a populated record
while browsing; invalidate on saved URL edits. Reuse the native decoder
at workspace startup without restoring tabs or touching WebKit's store.

### AGC-308 — Follow up the memory step using ordinary taps

Repeat AGC-287/305 on 9678e12 + UI-TAP-01 with 25 measured
samples after one warm-up. Look at consecutive blocks of five rather
than attributing every step to retained tabs. Medians of absolute
physical memory in kB: 26.0 304434, 305090, 306269, 306007, 306024;
27.2 110824, 111168, 112119, 111693, 111529. Neither sequence
repeated the earlier 27.2 sample-eight jump. Both stepped at sample
13 and subsequently fell. No causal or leak-free claim. Re-run the
separate two-burst Embed lifetime probe after GUI measurement.

### AGC-309 — Scroll the sidebar while dragging a tab grip

Nook v1.7.0 `NookTabsCore/TabReorderPreview.swift` keeps a preview
separate from its tree until release. Chromium Views
`tabs/dragging/dragging_tabs_session.cc` distinguishes pointer travel
from a reorder. Neither exposes this iPad sidebar to us. Keep a transparent
Representable grip as a MyPHP in-app drag source only, not a native data
transfer. MyPHP f7c36330 updates local coordinates as the list scrolls
and stops a cancelled touch. Add the local start-position delta to
window translation, then recheck the stable section keys on release.
No application timer, scroll polling or per-frame tree search.

### AGC-310 — Drop a pinned page into a touch folder

Nook v1.7.0 `NookUI/Rows/TabFolderView.swift` separates disclosure
from actions. Chromium `components/bookmarks/browser/bookmark_model.cc`
checks ancestry on a move. Use the existing saved tree, keep its depth
and owner validation and reject a folder over its own child. On touch,
make folder rows and inline editors the same height as pins. Reserve
the trailing grip for movement and the middle half of the destination
header for filing a pin. New folders take a localized default title.
Do not offer the desktop add-blank-to-folder action on WebKit: it does
not bind a saved URL. Verify containment by collapse, restart and
opening the child; indentation is inside the full-width accessible row.

### AGC-311 — Exercise two rows of real Favorites

Nook v1.7.0 `NookiOS/Chrome/FavoritesGrid.swift` uses a grid-wide
destination and an item context menu. Retain the Arc-based four
columns and precise slot move, rather than appending. Exercise two
rows through public sites, not synthetic catalog rows. Re-query the
same named buttons after a cold launch; verify both the dragged tile
and displacement of its neighbor. Use the opt-in flag with a clean
catalog; public page names and availability are external dependencies.

### AGC-312 — Scroll overflowing Favorites without changing order

Nook v1.7.0 `NookiOS/Chrome/FavoritesGrid.swift` selects a live
session on tap and appends a dropped ID, with no three-row viewport.
Chromium iOS `bookmarks/ui_bundled/home/bookmarks_home_view_controller.mm`
separates URL drops from mutable bookmark rows. Neither owns this
Arc dock. Keep the same 55×48 pt cells, 8 pt gaps and 16 pt icons.
In touch overflow only, build rows in a direct lazy stack, using
the same tile content. Hand the window a local order and source ID,
never a URL. Resolve the cell under the lift, validate the order
against the active profile and persist once, outside rendering. Ask
for a frame after the deferred commit. Direct gestures on smaller
grids and desktop drop semantics are unchanged. No new per-move
PHP scans or database reads. Headless 81-tile scrolling still built
the tail (8.19 ms median vs 8.08 before): MyPHP's lazy row budget
currently uses the larger of the list and window heights.

### AGC-313 — Verify viewport-bounded Favorites across 81 cells

Keep the shared grid and the AGC-312 references. The cost was not
image processing or storage but row construction. MyPHP 37743757
uses the list height after layout, with the existing gap correction
on expansion. This limits rendered rows, not the size of the model.
Headless with 1032×1376 pt and 81 tiles, 100 wheel frames, against
77d92f1f: median 8.07→3.10 ms, p95 9.14→3.32 ms. The previous build
also failed the tail-absent check. No 1000-node warnings in either
sample. Not a physical frame-rate measurement. The UI test checks
opposite-edge drags after the source leaves the rendered rows and
relaunches; use a disposable fixture, never a real saved catalog.

### AGC-314 — Verify inline rename and nested folder disclosure

At Nook v1.7.0 (d4cc502a), `Packages/NookUI/Sources/NookUI/Rows/TabFolderView.swift`
uses a focused draft, submission, focus loss and escape. `ContextMenus/FolderContextMenu.swift`
distinguishes a sibling from a child. Chromium iOS `bookmarks/ui_bundled/home/bookmarks_home_view_controller.mm`
presents a folder editor. Keep our shared Arc-calibrated inline field
rather than adding another sheet. The existing touch editor selected
the localized title and submitted the replacement with Return. Verify
parent and child independently, including a cold start while folded.

### AGC-315 — Move pinned folders with their children on touch

Nook v1.7.0 `Packages/NookUI/Sources/NookUI/Rows/TabFolderView.swift`
highlights the destination independently of disclosure. Chromium
`components/bookmarks/browser/bookmark_model.cc` rejects moves to
descendants. Keep our 20 pt indentation and 44 pt grips. Snapshot
the visible keys and depths and the moving subtree height once, not
on every frame. Use the actual grab offset. Center highlights a
folder, the insertion line follows its target depth. A drop above
a parent lifts an item out. The existing saved model checks the
destination again when committing. No new native or database API.
The maximum of five folder levels counts hidden descendants too.

### AGC-316 — Confirm removal of nonempty folders before closing pages

Nook v1.7.0 `Packages/NookUI/Sources/NookUI/ContextMenus/FolderContextMenu.swift`
sends the close intent directly. Chromium iOS `bookmarks/ui_bundled/home/bookmarks_home_view_controller.mm`
offers an undo snackbar. Our folder removal also closes live pages,
which cannot be reconstructed by undoing a database edit. For iPad
use a native warning before deleting a nonempty folder, not a promise
to restore a closed session. Cancel is preferred. Recheck the window,
selected space, item IDs, parents, titles and addresses after the
dialog; reject changed branches. Only the explicit menu command walks
the tree. Empty folders and desktop actions are unchanged. Use matching
MyPHP a1d2e4a2 PHP and launcher so UIKit receives destructive roles.

### AGC-317 — Navigate live history from the edges of the web page

Nook v1.7.0 d4cc502a `Packages/NookWeb/Sources/NookWeb/PageSession.swift`
turns on implicit WebKit navigation. Its `PageSession+SwipeBack+macOS.swift`
distinguishes an unconsumed wheel swipe from page scrolling. For an
isolated page, implicit cross-origin history lacks a host token before
the WebKit cursor moves. Do not change those checks. Chromium iOS
`ios/chrome/browser/side_swipe/ui_bundled/side_swipe_ui_controller.mm`
and `side_swipe_navigation_view.mm` inform the page-edge width (20 pt),
minimum distance (32 pt), velocity projection (100 ms) and threshold
(53%). No saved screenshot or interactive transition is presented.

Use the existing `PageOptions` opt-in for real iPad browsing only.
MyPHP 870176e8 owns movement and cancellation in UIKit, validates
the visible page, frame, decision ticket and exact adjacent entries
again on release and calls the same native traversal as the toolbar.
There is no PHP per-move work, simulated link visit, JavaScript IPC,
or new origin exception. The leading edge starts at the document even
with the sidebar visible. Zoom and horizontal scroll views retain
panning. Tested direct touch in LTR only; embedded custom carousels,
RTL, hardware and snapshots are not qualified.

### AGC-318 — Show protected destination feedback during history swipes

Nook v1.7.0 `Packages/NookWeb/Sources/NookWeb/PageSession.swift`
and `PageSession+SwipeBack+macOS.swift` guard cleanup against a newer
swipe and describe a stranded snapshot over a restored page. Avoid
the private workaround. Chromium iOS `ios/chrome/browser/side_swipe/
ui_bundled/side_swipe_ui_controller.mm` and `side_swipe_navigation_view.mm`
separate snapshot and directional feedback. Use a 64 pt direction
badge and 100 ms rollback, but slide the actual clipped document;
use a 250 ms departure, revalidate, then fade the cover on commit.
This is not a replica of a cached-page transition.

MyPHP 1dd5c328 handles all per-frame updates in UIKit. The two regular
page creation paths opt into eligible hostname labels. Normal and
private workspaces may both be ephemeral, so use `isPrivate()`, not
store persistence. Never project document pixels, form contents, paths
or titles. An ordinary domain can itself identify a sensitive site;
this is not a detector. A hidden or superseded view drops its own card.
No second live page, snapshot cache, additional request or PHP renderer.

### AGC-319 — Keep the reading position through a history reload

A live WebKit history return can have the correct reading position
without a host correction. On the next toolbar reload the DOM can
report zero while UIKit still reports the old offset, or UIKit can
animate all the way back to zero after that initial report. The
27.2 trace measured 261, 261, 230.5, 139.5, 45.5 and later 3 pt.
Consuming the observer at the first change still lost the position.
Following AGC-318's Nook `PageSession+SwipeBack+macOS.swift` finding,
never keep a preview over the document to mask a late layout update.

MyPHP ab41c259 observes only the exact returned history item and a
reload with automatic restoration. It acts at the top, not at a
deadline, and refuses a correction during dragging, zoom, changed
geometry or after a replacement. The isolated native probe compares
the synthetic DOM and native view together and verifies observer
cleanup. `testEdgeHistory` leaves a scrolled IANA page for example.com,
swipes back, uses the actual Reload button and checks the section again.

### AGC-320 — Verify link coordinates after a cancelled swipe

A visible rollback did not prove a usable page. On 27.2 WebKit could
keep the link at x=497 instead of x=325 after the pixels had settled.
Waiting for the frame did not fix it. As in the AGC-318 Chromium and
Nook review, keep the visual transition separate from the real document.
MyPHP 21a92b11 now translates only the Core Animation presentation layer.
The model stays at identity. The app test requires the actual link frame
to settle within 1 pt in regular, query and private cases. Compare the
held card separately: the final 26.0/27.2 captures had 1,824/1,811 dark
label pixels on regular pages and zero on both redacted cards. This is
a simulator accessibility geometry check, not a VoiceOver speech test.

### AGC-321 — Offer explicit cross-site and new-tab actions

Rechecked Nook v1.7.0 `PageSession+Navigation.swift`,
`PageSession+UIDelegate.swift` and `WebContextMenuBridge.swift`: scripted
activation may be labelled a link; opener-dependent sign-in is distinct
from an independent tab. Chromium iOS `ios/web/web_state/ui/crw_wk_ui_handler.mm`
notes the same public gesture ambiguity. Its `ios/chrome/browser/context_menu/
ui_bundled/context_menu_configuration_provider.mm` uses grouped link actions,
background opening and explicit copy. Use MyPHP's native menu and existing
Arc toolbar slot; do not infer consent from recent touch or a URL pattern.

Only a deliberate menu action consumes the cancelled GET offer. The item
ID includes a monotonic sequence, even for two identical URLs. Recheck
the current visible tab, URL and loading state. Full draft review stays
available; longer hosts (>32 bytes) have no shortcut. No new IPC,
popup WebView, referrer forwarding, permission, storage or opener.
This is an O(1) host action; native WebKit owns loading. The button is
not automatic navigation, OAuth support or an anti-phishing guarantee.

### AGC-322 — Use native link menus without a destination preview

Nook v1.7.0 `WebContextMenuBridge.swift` distinguishes genuine commands
from events sent by a page. Do not introduce its script channel here.
Chromium iOS `ios/web/web_state/ui/crw_wk_ui_handler.mm` uses the public
WKUIDelegate link callback. Its `context_menu_configuration_provider.mm`
groups opening, background and copy actions; use native UIKit sizing and
the existing explicit foreground/background choices. WebKit's
`Source/WebKit/UIProcess/ios/WKContentViewInteraction.mm` registers the
interaction under `allowsLinkPreview` and can fall back on a nil
configuration. MyPHP 3b26abc5 returns a configuration with no preview
provider, ignores suggested actions and sends the selected intent only.

The browser revalidates the active page and public HTTPS policy using the
same method as toolbar choices. No implicit navigation, second WebView,
speculative destination request, clipboard write on hold or new PHP
bridge. This is not a file permission or a trust signal. A cached HTTPS
view can have no serverTrust; using the export predicate hid the menu on
27.2. Do not change TLS validation, lock or export decisions. Off-site
target selection, not dynamic PTI content, was verified on 26.

### AGC-323 — Request desktop or mobile sites per profile

Nook v1.7.0 `PageSession.swift` and `PageSession+Navigation.swift`
have no equivalent iPad content-mode selector. Chromium iOS
`ios/web/navigation/navigation_manager_impl.mm` (`ReloadWithUserAgentType`)
and `ios/web/navigation/crw_wk_navigation_handler.mm` apply a browsing
preference to WebKit. Use the public WKWebpagePreferences path, not
a spoofed header. MyPHP e8e85a0c keeps the original delegate decision,
including rejection, request identity and `allowsContentJavaScript`.
The app reloads through its normal command so a POST cannot be silently
resubmitted. Do not reconstruct an initial GET.

Use the existing Actions menu and MyPHP confirmation dialog. A nested
picker inside the popover rendered but selection never reached the setter.
Validate active page, profile and exact URL on selection. Store the
last 64 explicit host choices per profile in memory, discard them on a
store reset, and never share regular choices with private workspaces.
Only explicit changes and view creation copy the small map. WebKit looks
up each eligible main-frame request natively. Existing tabs do not reload
in the background. A website may ignore its requested presentation.

### AGC-324 — Qualify native video playback and picture in picture

Nook v1.7.0 `PageSession+UIDelegate.swift` delegates entering and
leaving full-screen video to the owning macOS window. Chromium iOS
`ios/web/web_state/ui/wk_web_view_configuration_provider.mm` opts into
inline playback and `crw_wk_ui_handler.mm` considers fullscreen during
permissions. On the two iPad simulators the system WebKit media document
and AVKit already supply these controls. No JS player, new fullscreen
permission, media decoder, audio entitlement or PHP per-frame work.

Use MDN's public CC0 flower sample. ffprobe reported H.264, 960×540,
5.005 seconds and a silent AAC track. The WebKit play and seek frames
overlap, so use the center of the rendered video. Verify playback by
elapsed time and Pause, not just the button. AVKit can keep the inline
view in the accessibility tree, so measure the system media rectangle.
PiP controls belong to SpringBoard; the short clip can end before a
Pause tap arrives, so observe playback then completion and restore via
the system action. Require the inline control to be hittable again.
Only direct HTTPS MP4 is qualified here, not DRM, embedded third-party
players, site scripts, sustained background playback or physical devices.

### AGC-325 — Follow server redirects on approved HTTPS loads

Nook v1.7.0 `PageSession+Navigation.swift` keeps document policy separate
from link routing. Chromium iOS `ios/web/web_state/ui/crw_wk_ui_handler.mm`
does not have a reliable activation bit for popups either. Do not turn
`LinkActivated` into a permission. Enable MyPHP IOS-WK-64 (d2daf92d)
only on online isolated pages. The native launcher tracks one host GET
and at most eight HTTPS origin changes, retaining the 26 request label
or 27 navigation identity. Every destination still passes the same PHP
public-authority filter before the provisional origin changes. No POST
replay, automatic window, form, history or script-navigation grant.

The installed builds reached the canonical IANA document from the bare
host, then required review for the PTI link. Loopback request receipts
covered default refusal, bidirectional GET changes and a PHP-side policy
veto simulated by the probe. The SDK still exposes the public geolocation
decision from 27 only; the website-script control verified the 26 boundary.

### AGC-326 — Exclude authorization callbacks from automatic visits and restore

Nook v1.7.0 `PageSession+UIDelegate.swift` checks provider paths and
completion parameters for detached pages. Chromium iOS `crw_wk_navigation_handler.mm`
separates provisional redirects and committed destinations. Do not infer
login success from those fields. Reuse BrowserRouting's OAuth detector
and check decoded query/fragment names at the history and snapshot gate,
including restore of existing records. This bounded URL check is not on
a scrolling path. Keep URL admissibility for display and media separate.
A heuristic can exclude ordinary pages using `state` or `code`, and
cannot detect secrets in arbitrary paths or titles. It does not scrub
WebKit's live history, explicit bookmarks, site data or older backups.

MyPHP a2322aef drives two loopback hosts through an existing-provider-session
GET flow (wrong state, denial, code and clean account URL). The simulated
relying site, not the browser, checks the callback. No real credential,
token exchange or interactive provider login. The installed test uses a
synthetic fragment on IANA and an ordinary Example Domain history control.

### AGC-327 — Verify segmented HLS playback through a segment boundary

Nook v1.7.0 `PageSession+Media.swift` samples DOM state; Chromium iOS
`wk_web_view_configuration_provider.mm` relies on inline WebKit playback.
Keep decoding and control handling in WebKit. Test Apple's public BipBop
4:3 HLS test-pattern master playlist in the signed app. A direct media
document may already be playing when observed. The initial Play-only
wait failed on 26; a center tap with hidden controls revealed rather
than paused them on 27. Observe actual playback, require advancement
past the 9.97667-second first segment, then reveal controls and pause.
Both rendered Gear 4 at 00:00:11.14. This is clear HLS VOD, not encrypted
media, a third-party web player, ABR switching or live latency evidence.

### AGC-328 — Declare and exercise WebKit background audio playback

Chromium iOS `ios/chrome/app/resources/Info.plist` and Apple's
[media playback guide](https://developer.apple.com/documentation/avfoundation/configuring-your-app-for-media-playback)
declare background audio. Nook v1.7.0 `PageSession+AudioDevice+iOS.swift`
relies on page observations, not hardware output. Add the `audio` mode
alongside `processing`; leave session activation, streaming and routing
to WebKit. No artificial keepalive, forced app audio session, background
location or new capture grant. MyPHP still resets capture on background.

The baseline advanced 19 seconds around Home, too short to assess
suspension. An initial test incorrectly required the UI process not to
suspend. Both suspended around 33 seconds. The corrected test uses Apple's
audio-only BipBop HLS rendition, observes suspension, then watches for
termination for a further 65 seconds before activating. Both clocks advanced
99 seconds and still offered Pause. This measures the player timeline,
not acoustic output, a guarantee of continuous audio, lock screen controls
or multi-hour physical-device operation.

### AGC-329 — Offer a single same-origin related window in site settings

Nook v1.7.0 `PageSession+UIDelegate.swift` creates a related view
for sign-in flows. Chromium iOS `crw_wk_ui_handler.mm` also requires
the configuration supplied by WebKit and documents the gesture gap.
An independent tab cannot reconstitute the opener. Do not infer trust
from a URL pattern or private gesture metadata. A regular iPadOS 27+
user may grant the current secure foreground document one `window.open`
GET to the exact same origin within 20 seconds. The site may spend
that grant; do not offer it in private browsing or for hosts over
32 characters. Ordinary links and target=_blank retain their own policy.

The PHP settings dialog captures the native context. Recheck at selection
and window creation. MyPHP owns the system form sheet, shows the host,
uses the opener's isolated store and content controller, and keeps the
normal TLS, response and permission checks. No child PHP events or app
bridge. One child, no nested window, foreign navigation or file grant.
The child can communicate with its opener as a same-origin web page;
it is not a fresh security principal. This is not a general provider,
paywall, banking, or payment integration.

### AGC-330 — Return from provider-hosted consent on a single navigation

Nook v1.7.0 `PageSession+Navigation.swift` considers completion when
an OAuth page finishes. Chromium iOS `crw_wk_navigation_handler.mm`
separates provisional redirects from commits. Do not infer identity
from a callback parameter, copy a form, or consider a redirect proof
of sign-in. Enable MyPHP IOS-WK-67 only on the standard iPad path.

The direct host load must land exactly one origin away. Its landing
page may POST to itself. The native delegate binds the form navigation
to one WKNavigation and can accept a bodyless server GET back to the
original origin, still subject to public HTTPS policy. The first attempt
failed: the 303 and clean GET retained FormSubmitted, not Other. The
two-host server checked exact request receipts, including no third-site
or method-preserving cross-site POST. On 26 the host's original GET label
cannot authenticate a separate web form, so that return stays off.

These are synthetic provider and relying-site endpoints. No real account,
credentials, paid transaction, multi-step provider, token exchange or
unrestricted cross-origin window is implied.

### AGC-331 — Allow public secure WebSockets on standard pages

Nook v1.7.0 `ContentRuleListCompiler.swift` uses compiled native WebKit
network rules, not a separate socket bridge. Chromium's
`content/browser/websockets/websocket_connector_impl.cc` carries the
origin into the network stack. Keep TLS, cookies and origin handling in
WebKit. Generate the online list once; standard pages get the same DNS
authority and default port restriction for WSS as for HTTPS. WS remains
blocked. This is URL filtering, not a DNS or local network firewall.
The 26 scriptless and offline policies do not acquire a socket exception.

The opt-in Embed fixture sends a fixed public echo message via a fresh
view on example.com. A host evaluation on 26 only tests the negative
rule and is not evidence of site scripting. A loopback listener checks
that the TLS attempt did not even connect.

### AGC-332 — Admit isolated cross-origin HTTPS frames

Nook v1.7.0 `PageSession+Navigation.swift` limits tab routing to the
main frame. Chromium iOS `crw_wk_navigation_handler.mm` distinguishes
subframes for navigation and error presentation. Use MyPHP 762fbc86 on
the online target only. Do not expose top-level navigation, PHP IPC,
capture or file grants to an iframe. WebKit applies the document's script
policy, framing restrictions and existing native network rules; there
is no PHP request interceptor. The opt-in Embed test inserts a public
Selenium child into example.com, verifies the parent cannot inspect its
DOM, then locates text through the native page find API. A separate
two-port fixture records GETs and verifies no foreign POST.

### AGC-333 — Remember one approved link direction in a live tab

Nook v1.7.0 `PageSession+Navigation.swift` and Chromium iOS
`crw_wk_ui_handler.mm` distinguish requested windows and links; neither
action type proves a physical click. Keep review by default. The optional
pair action authorizes that source host to open links to one specific
destination host in this tab, including site-activated links. Both pass
the public HTTPS checks. Reuse the selected-tab load; no popup, download,
private tab, overlong host or recognized authorization endpoint is eligible.
A WeakMap tracks just one direction per live view. A new choice replaces
it and resigning the workspace clears it. Server redirects still use
their separate checks; this is not a final destination guarantee.

### AGC-334 — Distinguish a lost Command modifier from an address action

Nook v1.7.0 `KeyboardShortcutManager.swift` maps commands rather than
plain letters. Chromium iOS `browser_view/ui_bundled/key_commands_provider.mm`
returns UIKeyCommands and considers focus and keyboard visibility separately.
The installed cold diagnostic again failed on 26.0 (0/2) and passed on
27.2 (2/2). A disposable simulator-only launcher recorded only command
registration, scene state and the synthetic L/Command flags at the root
controller, without changing routing. In the failing run UIKit delivered
L with modifierFlags 0 despite XCTest requesting Command; 27.2 delivered
1048576 and invoked the action. Both had five registered commands, a key
window and an active scene. Holding the modifier via XCUIElement's public
performWithKeyModifiers API separately still produced zero on the 26 event
and key. No tracing is in the app. Do not turn a plain L into Command-L,
prime a hidden text field, or retry. Keep the opt-in cold failure visible.
This evidence is specific to simulator event delivery, not physical input.

### AGC-335 — Follow bounded same-origin redirects for fresh downloads

Nook v1.7.0 `NookiOS/Downloads.swift` relies on WKDownload and Files.
Chromium `ios/web/download/download_task_impl.mm` distinguishes the
original request from the redirected resource. Retain our explicit
Files confirmation, generated filename and limits. Opt into MyPHP
d7e92cf9 on regular online pages only. The native job follows at most
three same-origin HTTPS GET hops; redirected downloads do not inherit
resume validators or checkpoints. There is no URL forwarding in PHP.
The offline fixture compares staged bytes and server receipts. The
installed Selenium test cancels Files without overwriting prior tests.

### AGC-336 — Save eligible files from the native link menu

Nook v1.7.0 `NookiOS/Downloads.swift` and `WebContextMenuBridge.swift`
separate the link interaction and transfer. Chromium iOS's web context
menu provider checks download restrictions. Use MyPHP 39ed5696's
optional fifth label only in regular online views. The candidate must
still be current, same-origin, in a secure foreground view at selection,
and approved for this tab when PHP receives the native event. Reuse the
toolbar download checks and one-shot WKDownload candidate; never load
the link in advance or grant arbitrary downloads via a web event.
XCTest waited for menu quiescence twice; process samples showed a
sleeping main run loop and the test waiting on automation, not product
work. Reviewed the menus at the same scale; no layout change to desktop.

### AGC-337 — Preserve one sign-in return across provider-local form steps

Nook v1.7.0 `PageSession+Navigation.swift` tracks the sign-in flow
separately from tab routing. Chromium iOS `crw_wk_navigation_handler.mm`
considers redirect safety and the POST to GET transition separately.
The single-form case dropped the return origin at an intermediate
provider document. Opt into up to three consecutive same-origin
provider form steps for one GET return, with a new WKNavigation
identity per step. Do not inspect credentials or copy form bodies.
The 26 request label still cannot prove the identity of a separate
web form, so 26 continues to refuse the cross-origin return.

Use separate simulated provider and client origins. Verify server
receipts for each form, refusal with insufficient budget, one clean
return, a shared regular session and an isolated control. No approval
on a third origin or a method-preserving redirect. A public GitHub
login page test is distinct from signing into an account. No real
account, paid transaction, token exchange or general SSO claim.

### AGC-338 — Opt in to local visit retention from Library

Nook v1.7.0 HistoryManager.swift skips ephemeral visits and pages results by profile. Chromium components/history/core/browser/history_backend.cc separates AddPage and deletion; WKWebView provides no shared Library. Use the existing indexed MyPHP Data queries and 200-entry per-profile bound, never a page-text index. A workspace-only marker enables future visits, not retrospective import. Revocation deletes all regular profiles’ visits in the same save. Website storage and session restoration remain separate.

### AGC-339 — Reopen a recent regular tab by stable identity

Nook v1.7.0 TabsController+Intents.swift reopens in the original container or a fallback. Chromium components/sessions/core/tab_restore_service_impl.cc separates historical tabs from restoring by ID. No WKWebView tab-restore service. Use the existing 50-row memory stack and a 10-item menu, rechecking identity, space and profile; no cross-space fallback. Consume on accepted open, never replay a form body, draft, or unconfirmed URL. Clearing history also clears matching closed items.

### AGC-340 — Remember exact-host website display choices across launches

Nook v1.7.0 SiteSettingsButton.swift addresses the current page store; no equivalent preferredContentMode persistence found. Chromium components/content_settings/core/browser/host_content_settings_map.cc handles off-record inheritance separately. Do not inherit here. Persist only explicitly selected host and mode in a unique per-profile record bounded to the 64 native entries. Apply before navigation, roll back on save failure, and remove on System Default or full store reset. Permission, popup and link grants remain transient.

### AGC-341 — Rank local saved and frequent destinations in the address panel

Nook v1.7.0 CommandPaletteView.swift and HistoryManager.autofillHost use local tabs, visits and a repeat threshold. Chromium components/omnibox/browser/history_url_provider.cc scores typed and host-only matches separately. Keep the Arc layout and original Go action; offer an explicit root row for a repeated visit, local pinned pages and profile favorites ahead of history, deduplicated against tabs. No inline IME mutation or speculative request. SQLite selects at most six saved rows; the last candidate set is keyed on query, profile, spaces and both revisions. In 300 warm repeated queries over 200 entries, 0.967 ms before vs 0.003 ms after (not cold search time).

### AGC-342 — Sleep untouched background visits on idle or memory warning

Nook v1.7.0 NookiOS/MemoryPressure.swift unloads hidden views on warning. Chromium ios/chrome/browser/tabs/model/inactive_tabs/utils.mm separates inactive, pinned and active tabs. Use MyPHP 89561a1a UIKit warning delivery after page events, the existing idle threshold and manual action. Only disposable first host visits with the same address and no recorded press, split, history traversal, transfer, capture, error, zoom or active selection qualify. Retain the last session holder. On wake allocate a fresh page and reject events from the old view by weak identity. This is not a DOM snapshot or a universal detector of unsaved drafts or playback; UIKit can still terminate without warning.

### AGC-343 — Separate the iPad tab budget from live WebKit views

Nook v1.7.0 TabsController.swift and TabsController+Intents.swift separate visible pages and unloadable identities. Chromium iOS inactive_tabs/utils.mm also protects special tabs. Keep the Arc-calibrated shared ListView and the explicit 12-row private/fixture bound. A regular iPad catalog can now have 48 rows, including lazy restored rows. Target 12 attached views, preferring bundled starts, then least recently used eligible visits. Never force-discard protected documents to hit that target. Remount a selected start page in its original session. The row and native budgets are safety choices, not device capacity estimates.

On a busy host the first forced full headless rebuild benchmark reached 22.32 ms at 48 rows. A repeat gave 6.13 ms and the final headless restore test 7.66 ms at 1032 pt and 2.10 ms at 480 pt. No 1000-node warnings; these are not display frame times. Physical scroll throughput and memory peaks with many interactive sites remain open.

### AGC-344 — Share the committed regular page with iPad activities

Nook 1.7.0 BrowserManager+UI.swift shares the current URL, Chromium iOS sharing/ui_bundled/activity_services/activity_service_coordinator.mm presents UIActivityViewController. Use that native controller through MyPHP 923ccf1a after closing Actions and matching tab, profile, URL and mode again. Exclude private tabs, uncommitted loads and known OAuth fields; explicit sharing sends the full eligible URL, not a clipped display label. The window-centered popover has no app-specific services. No clipboard fallback.

### AGC-345 — Keep PDF reading and search reachable on iPad

Nook 1.7.0 PageSession+PDF+macOS.swift relies on the document viewer, Chromium iOS ActivityServiceCoordinator distinguishes document MIME. Keep the actual WebKit viewer and its native search aggregator. The URL suffix here only shortens the title, never grants a content capability. A long untitled PDF URL had displaced the toolbar actions entirely. Use a bounded document basename instead; never change the address or desktop commands.

### AGC-346 — Save inline PDFs through the regular Files workflow

Nook 1.7.0 PageSession+PDF+macOS.swift saves main resource bytes via a platform-specific path. Chromium iOS activity_service_coordinator.mm uses MIME and file activity. With public WebKit use MyPHP 99269c94 to re-fetch the exact PDF on explicit action. The .pdf path only selects the affordance. Check a matching native PDF commit, HTTPS security and the actual response MIME, no redirects; the file can have changed. Restrict the desktop HUD to desktop; its hidden commands conflict with touch actions.

### AGC-347 — Print a visible regular iPad page through UIKit

Nook 1.7.0 WKWebView+Print+macOS.swift attaches an operation to the window; Chromium iOS print_tab_helper.mm and print_activity.mm wait for a valid presenter. Use the existing shared printCurrentPage after Actions closes, with an exact tab and URL recheck. MyPHP a11a78a2 attaches the WebKit formatter directly to UIKit. No script-triggered host jobs, frame SPI or alternative engine.

### AGC-348 — Verify exporting a printed web page to Files as PDF

Nook 1.7.0 WKWebView+Print+macOS.swift and Chromium iOS print_activity.mm defer output to the platform. The system share action inside the print panel already generates a paginated PDF. Use that action with the chosen print settings; no new renderer, file permissions or PHP copy. This differs from downloading a newly fetched original PDF.

### AGC-349 — Declare add-only Photos use and verify native image actions

Nook 1.7.0 WebContextMenu.swift separates system image copy from link commands; Chromium iOS context_menu_configuration_provider.mm uses a URL-specific ImageSaver/Copy handler. Public WKContextMenuElementInfo only exposes linkURL. WKContentViewInteraction.mm gives standalone images its own preview and actions. Keep the native sheet for these images and our no-preview link handler for links. Declare add-only Photos intent in the iPad target, not read permission. Never auto-save or obtain an image through page IPC.

### AGC-350 — Read plain article text without replacing the live page

Nook 1.7.0 TabsController+Lookup.swift uses a restricted reader session for lookup, not a general article overlay. Chromium iOS reader_mode_tab_helper.mm checks eligibility and drops failed distillation. MyPHP 52bb2594 runs a fixed, bounded client-world text query without changing web JavaScript policy. Keep the original view mounted, render only verbatim text in a transient virtualized MyPHP sheet with local font sizing. Reject stale results on selection, commit and scene resignation. Not Readability parity; some pages have no usable article or multiple candidates.

### AGC-351 — Confirm public page translation in a separate iPad tab

Nook 1.7.0 PageSession+Translate.swift uses Apple Translation with a dedicated Swift content world and generation checks. Chromium iOS chrome_ios_translate_client.mm handles eligibility and UI. No public Objective-C equivalent for TranslationSession in this SDK. Reuse the existing desktop Google Translate website URL builder, not a new SDK or automatic script. Only offer on standard-mode, trusted regular simple HTTPS pages. Show the exact URL and target language in a native cancel-default dialog. Revalidate the site and document request on return. Never send page text, form data or session state from the browser. Do not treat the URL filters as a guarantee that a path is public. Keep the original tab, omit Google translation URLs from automatic visits and restoration. No claim of offline or in-place translation.

### AGC-352 — Review external HTTPS drafts before opening a new tab

Nook 1.7.0 NookiOS/RootView.swift forwards onOpenURL to navigate. Chromium iOS url_loading_browser_agent.mm delegates to scene interceptors. MyPHP already delivers scene URLs. Treat any caller as untrusted: a simple host/path only, reject the native 511-byte truncation boundary and sensitive addresses. Present one regular new-tab draft, never replace an edit, never load without review. UIKit custom scheme only, no HTTP registration, entitlement or default claim. MyPHP currently has one UIWindow/Metal input and permission owner and rejects a second Window and WebView transfer. Do not enable multiple scenes by Info.plist alone.

### AGC-353 — Switch and close ordinary tabs from a thumbnail overview

Nook v1.7.0 NookiOS/Chrome/TabSheetRows.swift shares space ownership with the sidebar. Chromium iOS snapshots/model/snapshot_tab_helper.mm avoids failed loads and stale results. The touch sheet uses stable ordinary row IDs and ListView, not a second page instance. MyPHP WKSnapshotConfiguration only on explicit overview entry, secure frontmost unmodified first visits with simple URLs only. Up to eight in-memory previews. Evict on touch, navigation, close, unload, private entry, memory pressure or resign. No eager capture of hidden pages or private image cache.

### AGC-354 — Extend iPad hardware keyboard commands for the workspace

Nook 1.7.0 KeyboardShortcut.swift defines numbered tabs, last tab, undo-close and zoom. Chromium iOS keyboard/ui_bundled/key_commands_provider.mm uses active UIKeyCommand registrations. Keep editing commands for the responder. Request exact modifiers on the regular workspace; resolve ordinary positions in this Space only. Recheck the owner and modal state before dispatch. No global hotkey, layout breakpoint or interpreting plain letters as commands.

### AGC-355 — Enable pointer input and scroll the tab sheet on iPad

Nook 1.7.0 sidebar TopBarView tracks hover while NookiOS relies on the platform. Chromium iOS extended_touch_target_button.mm enables pointer interaction. Let UIKit route indirect pointer events through MyPHP on the Metal surface and retain native WebKit handling in page holes. Do not change Arc geometry or introduce hover state on moving rows.

### AGC-356 — Review native link and text drops on the iPad address button

Nook v1.7.0 NookiOS/Chrome/TabSheetRows.swift treats drag identifiers as internal tab moves. Do not trust external strings as local IDs. Chromium iOS drag_and_drop/model/url_drag_drop_handler.mm offers one URL copy. MyPHP receives one provider on a declared target and rejects stale, oversized or invalid input. Distinguish untrusted drafts from host navigation. Require explicit submission in a regular workspace. No local file URLs, no automatic uploads or searches.

### AGC-357 — Isolate sheet accessibility and identify the current tab

Nook 1.7.0 NookiOS/Chrome/TabSheet.swift labels separate controls. Chromium iOS shared/ui/util/accessibility_util.mm adapts timing to VoiceOver. The defect here was hierarchy, not timing: keep existing sheet motion, exclude underlying web elements until dismissal and exclude the outgoing sheet immediately. Read the current host as an address value, never its query. Localize Current Tab in 34 catalogs and seal tab titles as verbatim text. Test the actual AX tree, not spoken output.

### AGC-358 — Verify a local Files text drop into the review draft

Nook 1.7.0 NookiOS/Chrome/TabSheetRows.swift accepts internal identifiers, not a file import. Chromium iOS drag_and_drop/model/url_drag_drop_handler.mm uses one item and a copy proposal. Test the existing MyPHP text representation with the local Files provider, not a fake path or a hand-crafted data event. Test only the known 14-byte public fixture. Leave the draft unsubmitted and check original bytes and download receipt before and after.

### AGC-359 — Reject unsupported scene and default handler claims in preview bundles

Nook v1.7.0 NookiOS/NookiOSApp.swift uses WindowGroup; WindowRegistry.swift owns activation and close. Chromium iOS scene_controller.mm shuts down per-scene dispatchers, and web_state_list.mm detaches a single owned web state. [UIKit](https://developer.apple.com/documentation/uikit/supporting-multiple-windows-on-ipad) requires independent scene connections. MyPHP iOS Window is a singleton, Backend polls a single view, WebView::moveTo throws, and the launcher shares input, presentation and accessibility queues. BrowserState deliberately rejects a preview sibling. Enabling a second session by plist alone risks misrouting user input and permission decisions. Before opt-in require per-scene surfaces and queues, explicit page ownership transfer with rollback, separate restore records, scene disconnect and simultaneous regular/private tests. [Apple default browser requirements](https://developer.apple.com/documentation/xcode/preparing-your-app-to-be-the-default-browser) include a managed entitlement, HTTP and HTTPS registration, and direct destination handling. This HTTPS-only, review-first preview does not qualify. Reject accidental registrations in staging and merged metadata; do not request a grant or intercept system URLs.

### AGC-360 — Open separate temporary iPad windows with scoped input and lifecycle

Nook 1.7.0 NookiOS/NookiOSApp.swift creates a WindowGroup; Packages/NookWeb/Sources/NookWeb/WindowRegistry.swift tracks active windows and removes them on close. Chromium iOS scene_controller.mm shuts down per-scene dispatchers before dropping a browser. Use UIKit connections through MyPHP 77ddf178, not an extra root overlay. Separate Metal pairs, queues, WebKit attachments including the history wrapper, accessibility, delayed input and URL delivery by live connection; the PHP executor and display link remain shared. Independent BrowserState per scene, one saved catalog writer. Secondary windows deliberately start with an empty scratch catalog and separate ephemeral storage. No private tab or URL restoration in a new window. Transient IDs are not session keys; reconnection of the primary while other windows remain uses the session identifier. No durable assignment across a process restart. Reject malformed manifests instead of enabling arbitrary delegates. First two probes missed a wrapped WKWebView or looked for a heading as static text; corrected attachment and checked independent tab selection, UIKit close and surviving address editing.

### AGC-361 — Move a live ordinary tab into a fresh temporary window

Nook 1.7.0 Packages/NookWeb/Sources/NookWeb/TabsController+Intents.swift distinguishes adopting a live detached page from reopening a URL across stores. Chromium iOS web_state_list.mm separates detachment from closing a web state. Use MyPHP ee80827a to move the existing isolated WKWebView and history wrapper only after the target connection returns a one-time random ticket (no website data in NSUserActivity). Check the same source page, tab, URL, state and 15-second lifetime; refuse a busy or wrong destination. Only the regular default ephemeral workspace can initiate this. The moved page retains its original transient website session; it is not converted to a private tab. Other new tabs in a temporary window use its separate ephemeral store. Keep the tab ID and listener object, rebind ownership after native success, reserve subsequent IDs and remove the original without creating a closed-tab record. Do not duplicate or replay requests when activation fails. This is a command to a new window, not a drag between arbitrary windows.

### AGC-362 — Keep the first reading position across address loads and keyboard dismissal

Nook 1.7.0 PageSession+SwipeBack+macOS.swift respects a document's manual scroll restoration. Chromium iOS side_swipe_navigation_view.mm handles swipe interaction; CEF is not the iPad engine. WebKit HistoryController.cpp and WKWebViewIOS.mm separate restoration from native layout. Following AGC-220/319, do not delay the next navigation. In the 26 loopback control, Back to /one landed at zero instead of 640 pt three times. The initial address load never recorded the preceding entry, unlike traversal. Capturing it fixed the synthetic probe but exposed a second real-window issue: the keyboard shortened the old viewport by 383 pt, with the same content width and height. Do not center a window that did not reflow. On 27.2 the DOM said zero, UIKit reported 257 then animated to 33 and zero. MyPHP d4284ca8 follows content size, then offset when needed, without forcing a correction at expiry. Preserve opt-out, current history identity, interaction guards and unchanged TLS/navigation policy. The identical on-device-style marker test runs in the signed simulator preview, not a web proxy.

### AGC-363 — Restore opted-in auxiliary tab sets by UIKit session

Nook 1.7.0 Packages/NookWeb/Sources/NookWeb/TabsController.swift attach/detach separates private trees and mirrors window selection. Chromium iOS scene_controller.mm distinguishes restored origins from new scenes. Use UIKit openSessions, not connection order or connectedScenes: a retained but disconnected scene can be reactivated by requestWithSession: after first paint. Include the live connection in the session set even during startup; an earlier 26 relaunch occasionally fell through to scratch storage. The primary owns SQLite. A second window has a separate, default-off switch: atomically save up to twelve ordinary HTTPS destinations and selection in its own session file, never copy titles, form state, named stores or private history. Validate before creating lazy tabs; remove abandoned snapshots on next connection. This is not a promise that UIKit retains discarded sessions or honors activation requests.

### AGC-364 — Drag a live ordinary tab into an existing iPad window

Nook v1.7.0 NookDragItem.swift and NookDragSessionManager.swift track a drag source and drop zone. Chromium iOS drag_item_util.mm uses UIDragItem.localObject; use that distinction without its external URL representation. MyPHP 63db86ed routes a long press on a local object only within this app and revalidates the source and destination. Per-window ID prefixes prevent collisions; commit only after synchronous WebKit transfer. Short pulls keep local sorting. No private, pinned, split, busy, named-store or cross-app moves. This does not merge cookie stores.

### AGC-365 — Filter curated ad and tracking hosts with WebKit content rules

Nook v1.7.0 NookiOS/BrowserModel.swift enables its blocker initially and NookBlocker/ContentRuleListCompiler.swift caches prepared lists. Chromium components/subresource_filter/core/browser/subresource_filter_features.cc gates a distinct Safe Browsing feature, not a WKWebView API. Use the existing 41 product domains, 82 root/subdomain block rules and the MyPHP ContentRules cache. Keep isolation rules first and immutable. WebKit handles request matching, not PHP. No downloaded list, injected script, tracking log or click counts. A WeakMap follows only the live view, including a move. Opting out does not replay a POST, remove the transport policy or grant a private exception.

### AGC-366 — Inspect the committed WebKit certificate chain without trust exceptions

Nook v1.7.0 AuthenticationManager.swift handles server trust challenges and exceptions. Do not copy its exception path. Chromium iOS page_info_view_controller.mm revisits security after load; certificate_viewer_webui.cc presents individual certificates. Use WebKit serverTrust and Security metadata through MyPHP ec05b956, no second connection. Suppress the action on unsupported, cached-without-trust, loading, private or insecure pages. Close on navigation, loss of security or resign. Virtualize the chain, display UTC times and complete fingerprints, never interpret subjects as markup. No explicit certificate trust or export.

### AGC-367 — Reset both WebKit media choices for the current document

Nook 1.7.0 NookWeb/PageSession+UIDelegate.swift checks quiet readers and each capture type. Chromium iOS permissions_tab_helper.mm distinguishes reset from permission grants. Keep the stricter document model. One reset applies a single zero mask to the original native context, which stops now-blocked capture without granting access. Invalidate stale replies and keep location off. Separate the current-tab blocker from document permissions. No changes to system consent or cookies.

### AGC-368 — Open system Password AutoFill settings and verify native login fields

Nook 1.7.0 AuthenticationManager.swift handles HTTP authentication, not WKWebView password-field storage. Chromium iOS ios_chrome_password_manager_client.mm and passwords_in_other_apps_coordinator.mm have their own credential backend. Do not expose the desktop vault to pages or inject scripts. Preserve WebKit native login fields on both SDK modes. Apple Password AutoFill and ASSettingsHelper.openCredentialProviderAppSettingsWithCompletionHandler: leave matching, unlock and provider selection with iPadOS. Do not present the shortcut in private browsing. No provider status inferred from field type or from launching Settings.

### AGC-369 — Verify fresh scene IDs and stable keys when restoring a split

AGC-364 introduced scene-local callback IDs to retain a live page across windows. As in Nook TabsController.attach, session selection must use saved keys, not transient callback names. The iOS Embed fixture still selected tab-1 by literal name and therefore never formed the split. Resolve actual identities separately before and after restoring, and compare the ordered persisted keys.

### AGC-370 — Audit signed browser privileges separately from WebAuthn availability

Nook 1.7.0 NookWeb/BrowserConfig.swift suppresses platform authenticator discovery pending approval. Chromium iOS ios_chrome_password_manager_client.mm dispatches to IOSWebAuthnCredentialsDelegateFactory and PasskeyTabHelper. Do neither in the preview: no credential IPC, JavaScript override, ASAuthorization request, credential creation or assertion. Apple [browser credentials](https://developer.apple.com/documentation/bundleresources/entitlements/com.apple.developer.web-browser.public-key-credential) require separate approval for arbitrary relying parties; [associated domains](https://developer.apple.com/documentation/authenticationservices/supporting-passkeys) are not a universal grant. Verify the signature and its actual entitlements in addition to Info.plist. Keep the custom review scheme; default [browser entitlement](https://developer.apple.com/documentation/bundleresources/entitlements/com.apple.developer.web-browser) and HTTP(S) routing require an approved separate target.

### AGC-371 — Measure cross-device sync boundaries with disposable offline replicas

Nook v1.7.0 BrowserManager.swift and ExtensionManager.swift explicitly use cloudKitDatabase: .none for local stores. Chromium iOS sync_service_factory.mm separates identity, consent, device, account and local bookmark services. MyPHP Data provides a SQLite catalog, not an account transport. Two disposable local catalogs kept stable space and favorite IDs, but a raw copy also carried the website-storage consent and a synthetic back list. Rename vs deletion diverged; a union would resurrect the deletion. Equal names and URLs produced unrelated identities. Never upload or file-sync the store.\n\nIf authorized, start with explicit opt-in for individual ordinary favorites, not a whole-profile copy. Use an account-scoped ID and version, device-local mapping, tombstones and conflict resolution before importing into a chosen profile. Keep history, private data, credentials, cookies, site consent, download receipts, certificates and all window state local. Require account separation, offboarding, deletion, quota and concurrent-edit tests on two devices before claiming sync. CloudKit needs container and signing approval; a cross-platform service needs a separate authorized design. No cloud or account was used.

### AGC-372 — Require a working keyboard after restoring and closing a window

AGC-363 follow-up: accessibility alone found both titles while one iPadOS 26 scene could remain black after a forced foreground process restart. Scene logs said active, display clock unpaused; providing requestingScene, deferring the activation to a manual command or maximizing did not reliably repair it. The symptom also appeared before a second activation request. Removed these experiments. No change to the shipping scene model. Even from Home the 26 simulator sometimes presented a black group. Keep the failing forced-launch case visible, and separately allow an actual reboot between creating the two fixtures and testing the reconnected pair. Exercise a Home transition before launch using SpringBoard visibility, close the front window and require the survivor to open the address keyboard with the actual remaining host before a second relaunch. This is not a fix claim for forced foreground termination.

### AGC-373 — Verify staged Range progress under delayed WebKit updates

Nook v1.7.0 NookiOS/Downloads.swift relies on completion, its desktop DownloadManager samples progress. Chromium ios/web/download/download_task_impl.mm distinguishes completion from intermediate state. Keep the existing controls and checkpoint ownership. MyPHP IOS-WK-87 (70aa6c44) samples only regular, partial, validator-backed private segment sizes at the existing cadence. Do not infer success from bytes or weaken the descriptor, response, origin or Files checks.

### AGC-374 — Bound silent download requests without timing out Files

Follow the same Nook/Chromium lifecycle comparison as AGC-373. WKDownloadDelegate distinguishes failure from completion. MyPHP IOS-WK-88 (4b3248ef) retires a silent start or body after 30 seconds without network activity. Expiry fails once, releases staging and reservation, and never retries automatically. Pause and Files do not share the network deadline. The original intermittent pre-Range stall did not recur in isolated repetitions; these forced-stall tests establish containment, not the original cause.

### AGC-375 — Protect attached iPad windows during session reconciliation

Nook v1.7.0 TabsController.swift attach/detach and Chromium iOS scene_controller.mm distinguish live owners from restoration. UIKit openSessions is still needed for disconnected windows, but in the AGC-363 startup omission case including only the incoming ID was insufficient. A synthetic partial listing let a third window overwrite the live primary key and unlink a live auxiliary snapshot before the duplicate-owner guard. Keep the connected tokens until closed, union their IDs with the retained listing only for ownership and cleanup, and never synthesize activation requests. No change to navigation or consent. A similar black-window report exists in an unrelated SwiftUI app ([Heeler #1174](https://github.com/ZingerLittleBee/Heeler/issues/1174)); this is not evidence that our failure has the same cause. The 26.0 forced relaunch still showed two black surfaces after this fix. Separate simctl relaunches also exposed a black peer, a black group, then a single full-screen session. No claim of recovery for sessions UIKit no longer retains.

### AGC-376 — Require an actionable Go key after returning from Home

The old navigation helper could send the first suggestion instead of checking the software keyboard when XCTest initially returned a zero-height frame. Require a nonempty keyboard and a hittable Go key before a single tap; no retries or suggestion path. Verify that a focused draft survives Home, accepts the rest of the host and submits. Repeat from a committed page after another Home. No product change, no hardware-keyboard assumption or claim about the cause of a missing keyboard.

### AGC-377 — Trim provisional start pages during rapid tab creation

Extend AGC-343 (Nook v1.7.0 TabsController and Chromium iOS inactive_tabs/utils.mm). A synthetic unpaced 15 → 48 burst attached 34 wrappers before the first blank commit. Allow only an offscreen, first bundled page with no committed URL, no pending destination and no recorded visit to retire early; keep the other eligibility and last-session-holder checks. Clear the spinner on retirement. Before the native fix the 27.2 baseline and then both early-close probes failed teardown. Diagnostic counts: no stores, views, delegates or zoom entries but unread state events. MyPHP IOS-WK-89 (3c80ac17) unlinks unread messages at destruction only. The broader launcher gate also found two obsolete global-based tests at 4b3248ef; 1a39e08c corrected the ownership assertions. On 27.2 the first combined UI test returned with an editable draft and loaded the submitted site but XCTest repeatedly waited 60 seconds for missing animation notifications. Stopped that preview manually. The same runner stalled again during typing, so interrupted it and repeated after a simulator reboot rather than bypassing keyboard checks. The peak is measured after each PHP action. A diagnostic native trace still saw 13 during create-before-release. Not a hard WebKit memory bound or a measurement of 48 network loads.

### AGC-378 — Separate a suspended window group from a desktop reveal

As in Nook v1.7.0 TabsController.swift (window ownership) and Chromium iOS scene_controller.mm (activation levels), visibility and process state are distinct. On the 26.0 simulator the Home gesture exposed SpringBoard icons but XCTest still reported foreground (4); terminating the process was followed by another foreground PID before any icon tap. Both retained titles were accessible in black, noninteractive windows. Bringing the group back via the Dock and moving a window did not restore the content. In a diagnostic run the system minimize controls still worked; after minimizing both, a background process restart restored both windows without reboot. Do not guess at a UIKit repair or destroy sessions. Keep the original Home case, and use the same strict assertions in a separate path which minimizes each named scene, observes background or suspension and checks termination before launch.

### AGC-379 — Rearm background tab checks when leaving Never

Follow AGC-342 (Nook v1.7.0 NookiOS/MemoryPressure.swift, TabsController.swift visibility, Chromium iOS inactive_tabs/utils.mm). The regular iPad workspace only armed its minute check on startup. A saved Never or a tick while disabled meant enabling it later had no effect until restart. Reconcile with the persisted preference, keep an existing minute tick for threshold changes, cancel immediately on Never and leave the independent memory observer installed. No desktop timer changes. The ordinary simulator fixture checks enable, change, cancel, re-enable and close. An opt-in AGC_TEST_IDLE_TICK=1 run used a temporary copy of the Embed host with just the test watchdog extended from 15 to 110 seconds and the launcher include resolved from the temporary directory. One background visit was backdated; expiry was handled by the real minute callback rather than a direct method call.

### AGC-380 — Share the idle interval picker with the iPad tab overview

Nook v1.7.0 NookiOS/MemoryPressure.swift handles pressure but has no equivalent timer picker. Chromium iOS ios/chrome/browser/tabs/model/inactive_tabs/utils.mm uses last activation and a preference to move tabs between lists, not a WKWebView release control. Keep AGC’s existing localized settings Picker, binding and choices intact and reuse them above the virtualized overview list. No new settings screen, network work or extra per-tab queries. The iPad overview is regular-workspace only. In the 26 screenshot the actual picker component was 140 × 44 pt; its static title was not the button. Both simulator captures retained the tab list and selected checkmark. No change to macOS pane order.

### AGC-381 — Load a new HTTPS tab without a competing start page

AGC-377 tested a burst of bundled tabs. Extend the Nook v1.7.0 TabsController.swift visibility and Chromium iOS inactive_tabs/utils.mm comparison to direct HTTPS opens. A new WebKit view used to issue the bundled HTML load immediately before its requested GET. Its stop then the GET start looked like a second navigation, correctly invalidating eligibility under the existing conservative rule. Before the fix each OS logged 96 loading starts across 48 direct visits. Both retained all 48 views and failed the budget assertion; stopped those test processes after failure. Reuse the existing restore factory option to skip the bundled load only when a validated destination follows, including saved homes, reopen, foreground/background and new split destinations. Do not weaken touch, navigation, history, split or last-session-holder checks. No change to rules, page creation or network permissions. Afterward both logged 48 starts, 48 main-frame finishes and 36 eligible releases. The count is sampled at completed visits; it does not bound in-flight or protected tabs. The first 27.2 long press selected the adjacent Further Reading heading instead of the link (screenshot and Copy/Look Up AX menu); the unchanged rerun used the correct native menu. Both simulators still logged long XCTest animation waits around context menus. On 26.0 the first split rotation switched into a retained 876 pt floating window instead of expanding. A diagnostic tap missed the window controls at y=31, then system Zoom at the measured y=55 restored 1376 pt landscape. An immediate rotation and forced app launch produced a black window even with one scene; the keyboard failed to appear. After a full simulator reboot the original assertion again failed (landscape was narrower). A separate window-relative probe passed both rotations, retained content and pane close on both systems; keep its test change separate. MyPHP IOS-WK-90 (905e3b78) adds an opt-in test watchdog, not a longer production timeout.

### AGC-382 — Measure split rotation against the actual window

AGC-270/279 follow-up. As in Nook v1.7.0 RootView+iPad.swift, let the system choose the window. Rotation can restore a narrower floating scene even when portrait fills the display. On the 26 simulator the old test twice failed on 372 vs 471 pt after dragging the divider 100 pt. The layout was correct: window 1032 → 876 pt, combined panes 742 → 586 pt. Check that the delta tracks the actual window within 2 pt and that the ratio remains within 0.015 instead of assuming landscape always widens it. Keep the original drag, portrait return, both documents and close assertions. This is a regular-width resize test and must still observe a size change, not a compact transition.

### AGC-383 — Require a real navigation after a cold Command-L

Follow AGC-334 (Nook v1.7.0 KeyboardShortcutManager.swift, Chromium iOS key_commands_provider.mm). Keep one synthesized command, no app retry, a separate plain-letter control and count a miss even if tapping works. Verify editor value, submit through XCTest text input, assert live web text and confirm process exit. A plain simulated key hid the software keyboard during the previous mixed key/Go run on 26.0. A disposable launcher recorded only return categories and modifier flags. On both versions XCUIKeyboardKeyReturn produced no Return press or committed newline at the view, XCUIKeyboardKeyEnter delivered other keys with Control (262144); neither submitted. A literal LF via typeText delivered exactly one LF; synthesized Command-L reached UIKeyCommand with 1048576. This is not proof of physical Return. Removed instrumentation, verified clean binaries. The separate Home regression still requires the real software Go key. On 27.2 the first combined Home test stalled waiting for an XCTest animation notification with the completed draft visible; interrupted the runner and repeated after reboot.

### AGC-384 — Exercise the 48-tab boundary in a signed iPad workspace

Extend AGC-343/377/381. Nook v1.7.0 TabsController.swift and Chromium iOS inactive_tabs/utils.mm distinguish logical tabs from retained renderers. Count the real overview header rather than mounted pages or sidebar cells. Starting on example.com, synthesize 47 Command-T presses, confirm that another does not grow the model, close and refill one slot. Go to the background and return; require actual web text on Command-1 and the start control on Command-9. Screenshots show the first and last selections. During this single pass, one-second host ps samples of the preview PID reached 414800/518512 KiB on 26.0/27.2. These exclude separate WebKit processes, are not a footprint measurement and cannot establish a hardware limit. The 48-row 1032 pt headless average was 8.80 ms during concurrent simulator work versus 6.23, 6.46 and 6.43 ms on three subsequent runs. No sustained frame-rate claim.

### AGC-385 — Measure both download stalls with the production deadline

Follow AGC-373/374 (Nook v1.7.0 download lifecycle, Chromium download state and WKDownloadDelegate). A one-second test double cannot establish production elapsed time. MyPHP IOS-WK-91 (6f32eba4) omits the override on request and measures the two actual terminal callbacks using monotonic uptime. The loopback server waits for peer close; the transfer assertion still requires failure, no published receipt, no leased space, removal of staged bytes and no replay. These timings cannot attribute a callback to WebKit versus the owner timer. The first 26.0 run passed both stall cases but a later, separate non-Range continued progress check failed. Do not use the rerun to discard that failure.

### AGC-386 — Verify non-resumable progress in the foreground and a continued task

Follow the AGC-373/385 download lifecycle comparison. The initial 26.0 production-deadline run failed on the subsequent simulated continued task. A capped WKDownload counter at 249856 for a 262144-byte staged prefix reproduced that assertion on 26.0 and 27.2. This is a demonstrated failure mode, not proof of the original timeout’s cause. In MyPHP de6a6d99, regular advancing samples avoid an extra file check. A stalled count can catch up from a private nonempty partial regular file, excluding symlinks and full-length files. Compare against the recipient’s own progress, so continued system updates do not publish foreground bytes. Pause still requires a validator. No new permission, no receipt from file size, no background scheduler guarantee.

### AGC-387 — Enable isolated website JavaScript on iPadOS 26

This supersedes the static-only product decision in AGC-238g. Nook v1.7.0 `Packages/NookSettings/Sources/NookSettings/SitePermission.swift` distinguishes app-level handling from site decisions. Chromium iOS [CRWWKUIHandler](https://chromium.googlesource.com/chromium/src/+/main/ios/web/web_state/ui/crw_wk_ui_handler.mm) and the installed SDK’s `WKUIDelegate.h` mark the geolocation callback as iOS 27+. Neither is a backport. Keep the shared PHP permission sheet and show System for 26, not a fictional per-origin Block. No new prompt, grant, private selector, shim or website bridge.

MyPHP IOS-WK-93 (`88720562`) requires a Boolean opt-in and rechecks the ungranted, undeclared native host before accepting scripted 26 HTTPS and cross-origin traversal. The browser retains its separate creation and package checks. Treat `system-location` as script-capable for page content, search, secure sockets and translation, not as 27 `standard` for camera/microphone prompts, related popups or provider form returns. Keep existing host request attribution, certificate checks and profile partitions. No migration of scriptless cookies to a scripted store. No additional work in rendering or per resource.

The temporary diagnostic in an isolated signed preview invoked the browser API on secure example.com without saving coordinates. On 26.0 Core Location logged missing usage text; no position or error within 12 seconds, no grant. On 27.2 the delegate returned denial (code 1). This is not assurance of a particular outcome on devices. Removed the probe and checked both installed executables; the final UI tests require the Selenium page’s own two handlers to change the native tab title and visible body, not privileged host evaluation. The framework loopback test no longer patches the capability gate.

### AGC-388 — One application identity on macOS and iPadOS

Use the root `myphp.json` for both products' name, identifier, version and source artwork; the platform block is not a second identity. Nook v1.7.0 `NookiOS/NookiOSApp.swift` separates scene entry from the shared product; Chromium [iOS resources](https://chromium.googlesource.com/chromium/src/+/main/ios/chrome/app/resources/BUILD.gn) keep iOS artwork in an app icon catalog. Reuse neither project's artwork. Stage only the iOS platform block and shared fields, never desktop CEF configuration, HTTP(S) registration or location purposes. The 824 px white macOS tile (AGC-162) has a centered gradient mark; GD copies its central 640 px including the complete mark onto white and resamples the tile at build time. No runtime image processing. MyPHP `c8dcdf2b` compiles the catalog before signing. The OS supplies the corners. The old preview ID remains a separate sandbox, with no automatic data migration, removal or keychain sharing. Test the new ID on a disposable simulator, not over a user's existing installation.

### AGC-389 — Apply the shared identity rule to new targets and TestFlight

Treat identity as a product decision, not a consequence of the rendering engine or test channel. See MyPHP WF-05 (32bd404a): both native and 3D scaffolds carry the rule and a package check. Keep an existing store identifier stable and assess updates and storage before agreeing to a separate installation. Distribution is a different check: the local MyPHP iOS packager signs with a profile and matching local identity; an Xcode archive workflow with automatic export is not implicit in a CLI simulator build. Confirm the actual path and app record before authorizing upload.

### AGC-390 — An inspectable iPad device archive before signing

Use MyPHP IOS-TF-01 (`e19966e1`) with the existing staged app. Set `ios.minimumVersion` to 26.0; check the Mach-O and the bundle rather than inferring compatibility from the SDK. An app record, authorization to use the team, signing, validation and upload are distinct from an offline archive. No credentials or generated Xcode project belong in this repository.

[Apple's required-reason categories](https://developer.apple.com/documentation/bundleresources/app-privacy-configuration/nsprivacyaccessedapitypes/nsprivacyaccessedapitype) and [reasons](https://developer.apple.com/documentation/bundleresources/app-privacy-configuration/nsprivacyaccessedapitypes/nsprivacyaccessedapitypereasons) govern `ipad/PrivacyInfo.xcprivacy`. The device binary imports file metadata and filesystem calls; the launcher uses `systemUptime` for local deadlines. Declare app-container and user-selected file metadata, elapsed time and local write capacity. Before replacing the primary owner or an auxiliary snapshot, check room for the new bytes alongside the old file. On low space keep the old snapshot and surface the existing save failure or temporary-workspace notice; if capacity is unavailable, still handle actual write failures. Do not send capacity or timestamps to a website. Recheck disclosures, including any new SDK, telemetry or data collection, before distribution.

### AGC-391 — Distribution signature and the App Store Connect boundary

Keep the iPad distribution entitlement check separate from a successful Xcode export. A signed device IPA exposed that `codesign -d --entitlements` may write `[Dict]` rather than a plist; request XML explicitly. MyPHP IOS-TF-02 (`27b3616c`) archives without unlocking a local development key and applies automatic signing at export. Verify the internal-only flag, the extracted signature and the profile before validation. A universal developer identifier does not create an iOS app record. The public App Store Connect API specification 4.6.1 lists GET, not POST, for `/v1/apps`; follow [Apple’s Add a new app workflow](https://developer.apple.com/help/app-store-connect/create-an-app-record/add-a-new-app/). No new browser permissions or external testing.

### AGC-393 — First launch uses the shared welcome and search preference

Reference: Nook 1.7.0 `Onboarding/OnboardingView.swift` owns the stage transition and skips unavailable choices; Chromium iOS `ios/chrome/app/scene_controller.mm` gates startup by scene. Neither supplies the AGC workspace in WKWebView. Keep macOS onboarding as the visual reference; use the same profile preference, stages and back/finish behavior, without reading desktop profile directories or claiming Chromium on iPad. Never put a second setup flow in a temporary or private window. No new rendering or storage engine is needed.

### AGC-394 — Open a draft before creating a tab

Nook 1.7.0 `CommandPalette/CommandPaletteView.swift` opens the submitted destination and `Packages/NookWeb/Sources/NookWeb/TabsController.swift` separates new, background and replacement placement. Chromium iOS `scene_controller.mm` distinguishes external launches. AGC `app.php` / `startLikeArc()` is the product baseline. Use the shared palette on empty launch, sidebar New Tab, ⌘T and Actions. No empty WebKit tab before submission. Keep existing restored pages and move tickets; private windows, empty split panes and lifecycle fixtures still need an explicit page. Existing TLS, redirect and URL review gates govern submissions. No new native work: avoid allocating a page altogether.

### AGC-395 — Let the sidebar own navigation on a regular tablet

Nook 1.7.0 `App/Window/WindowView.swift` keeps window controls with the sidebar; Chromium iOS `scene_controller.mm` and `omnibox_text_field_ios.mm` keep scene and input actions separate. Align to AGC macOS instead of copying a phone toolbar. MyPHP UI-SPLIT-04 (676f6d7a) renders sidebar tools in regular touch columns. Compose once using the same context placement as NavigationSplitView; no extra breakpoint, stored device mode or page. Center the palette over the visible document. Keep Close and Find accessible without hover, offer and capture decisions in a transient page bar, and navigation in collapsed or hidden detail.

### AGC-396 — Keep the Favorites target visible and accept the tab grip

Nook 1.7.0 `Nook/Components/Sidebar/PinnedButtons/PinnedGrid.swift` retains an empty drop target. Chromium iOS `url_drag_drop_handler.mm` distinguishes dragging content from a navigation. Reuse the AGC desktop 12 pt dashed container, 20 pt star and 13/12 pt text. Keep the first tap as an extra input, not a different layout. The runtime resets hover coordinates to (-1, -1) before lift, so keep the original window press point plus translation. Commit only the same eligible document, through the existing profile-aware destination logic. No new serialized payload or per-frame table scan.

### AGC-397 — Add Tab to Folder uses the shared draft

Nook 1.7.0 `Packages/NookUI/Sources/NookUI/ContextMenus/FolderContextMenu.swift` passes a parent on new-tab placement. Chromium `url_loading_browser_agent.mm` checks eligibility before placement. Follow the AGC macOS draft instead of opening a default web destination. Only a submitted, eligible URL creates a folder pin. Keep the existing WebKit navigation boundary, exclude sensitive callbacks, validate ownership through BrowserSavedItems and undo the new pin on a failed WebKit mount. Reuse the existing confirmed subtree deletion on touch.

### AGC-398 — Use the shared General settings on iPad

Reference: Nook 1.7.0 `Nook/Components/Settings/SettingsWindow.swift` routes a selection to the current pane; Chromium iOS `scene_controller.mm` presents settings from the current scene. Use AGC’s actual General Form, icon, language and engine bindings. An iPad page sheet replaces the macOS window. Keep the WebKit retention confirmation, activity timer and Space theme editor; omit unsupported desktop app, CEF and profile operations. Do not expose settings in private/temporary windows. No settings store or native UI fork.

### AGC-399 — Create commands first; verify the same native window size

Nook 1.7.0 `App/Window/WindowView.swift` and Chromium iOS `scene_controller.mm` keep transient controls with their owning window. Keep AGC macOS’s existing six creation actions and sequence first; place the extra window, settings and WebKit commands below. No new routing, cross-scene data sharing or extra engine instances. AGC-288 remains the baseline.

Compared actual light 867×773 pt, 2x native captures (1734×1546) on macOS (isolated PHP UI, no page) and 26.0/27.2 Release simulator windows. Same 260 pt sidebar, 12 pt Favorites border radius, 20 pt star, 13/12 pt message, 17 pt semibold palette centered over the detail, 40 pt menu rows with 22 pt icon boxes. macOS popover is a separate 230×280 pt window, not part of the root screenshot; the iPad menu is 284 pt wide and taller for the extra actions. Differences retained: desktop inactive versus iPad active accent (sample x600 y150: #bfd5ee vs #8cbcf2), system safe areas, tablet 44 pt touch rows versus 36 pt and hardware keyboard availability. Not pixel parity. The CEF shutdown failure in AGC-393 remains separate from native UI capture.

### AGC-400 — Keep consent explicit in General settings

Toggle accepts its binding by reference. Pass a local Binding just as in the menu, not the result of a function call. Keep confirmation outside the sheet; cancel must leave website retention off. The isolated headless fixture reduces motion so two consecutive sheet transitions settle before dispatch. Actual taps with normal animations remain a separate check.

### AGC-401 — Separate the export reservation from delivery

For build 2 an empty AWAITING_UPLOAD record appeared during Xcode export, before validation. Reconcile the app, platform, version, creation time, received date and file types before proceeding. Neither an empty reservation nor validation metadata is a delivered IPA. After a single upload, check server processing, build audience and group membership independently; never resubmit based on a local resume-file diagnostic alone.

### AGC-402 — Use desktop measurements in the tablet source column

Reference: Nook 1.7.0 `App/Window/WindowView.swift`, `Nook/Components/Sidebar/{SpaceSection/SplitTabRow,PinnedButtons/PinnedGrid}.swift` (selection and drop destination belong to the source list), Chromium iOS `ios/chrome/browser/toolbar/ui/vertical_sidebar_view_controller.mm` (window-owned actions). Neither provides AGC’s desktop chrome. Follow the actual 633536a macOS composition, not the old tablet defaults. MyPHP UI-SPLIT-05 (0508cae5, guide a2ab17ae) lets the existing tagged controls opt into small metrics. Keep one 36 pt source row, 38 pt pitch for drag, 16 pt fallback icon and 13 pt medium title. No scaling of web content. Render a 36 pt address bar with 12 pt title and 11.5 pt magnifier, keep the 44 pt address and dock button targets. Retain a 44 pt wide grip, never make a scrolling title drag. This changes touch row density: check adjacent taps on hardware.

### AGC-403 — The + popover is for creation, not all iPad commands

Nook 1.7.0 `Nook/Components/Sidebar/SpaceSection/SpaceView.swift` separates contextual commands from New Tab. Chromium iOS `ios/chrome/browser/toolbar/ui/vertical_sidebar_view_controller.mm` keeps tools in the toolbar. AGC macOS’s + menu is the product reference. Share exactly six commands and their availability. Use the address row for More on iPad so the rest remain discoverable without a Mac menu bar. Both presentations block shortcuts and address drops. Account for MyPHP’s touch panel padding rather than copying a width from the desktop content view.

### AGC-404 — Extend the Space background only, not the hit regions

Nook 1.7.0 `App/Window/WindowView.swift` uses a focus-aware Space background and Chromium iOS `ios/chrome/browser/toolbar/ui/vertical_sidebar_view_controller.mm` separates the toolbar surface from its controls. MyPHP can extend just this noninteractive gradient into container insets. Neither content, gestures nor the keyboard get a different safe area. Resolve hint colors from the desktop light/dark themes to avoid UIKit’s neutral gray over the blue tint. No image generation, native capture hook or new platform API is needed.

### AGC-405 — Anchor Back, Forward and Reload across tab changes

Nook 1.7.0 `Navigation/Sidebar/SidebarHeader.swift` places Back, Forward and Reload above the address. `Packages/NookUI/Sources/NookUI/NavButton.swift` separates the symbol from its button. Chromium iOS `ios/chrome/browser/toolbar/ui/vertical_sidebar_view_controller.mm` keeps backward and forward commands grouped. The AGC macOS reference uses a 13 pt base × 1.2 symbol, a roughly 32 pt cell and a 2 pt gap. Keep these three actions trailing in a regular iPad sidebar, with touch-only Close and Find in the leading space. The compact stack retains its native navigation affordances.

### AGC-406 — One declaration per adaptive control, starting with popovers

Audit of 4c0fb7e: staging already copies the shared `view.php`, but `BrowserPadCommands` reads tab placement to infer the split, `BrowserWorkspace` emulates toolbar sizing, `BrowserWorkspaceChrome` calculates touch targets, and `BrowserCreateMenu` subtracts a private inset. MyPHP owns standard layout, available space, interaction metrics and presentation; the app owns commands, selection, shared visual choices and engine capabilities. Remove one compensation at a time with a framework regression and the same application fixture. Do not put browser dimensions into the framework. No new feature, storage, rendering hook or compute path.\n\nRevisited the AGC-403 Nook SpaceView and Chromium vertical sidebar references: neither requires channel-specific menu geometry. MyPHP bffe2e56 (UI-POPOVER-02) removes dropdown margins from declarative content. The app now specifies one padding, divider and width. Separators follow the Mac’s existing 12 pt band, not a second iPad rule style. Preserve existing Mac clipping as a separate issue.

### AGC-407 — The workspace reads the same layout environment as its split

The AGC-405 Nook and Chromium toolbar references do not define MyPHP window layout. Use the framework’s SwiftUI-style environment (3588a30c, UI-SPLIT-06). One `BrowserWorkspaceView` reads the split decision once for surrounding controls, instead of a touch-only wrapper probing tab placement and a separate desktop composition. A hidden column is not a collapsed stack. Keep hardware key delivery conditional on WebKit command capability; unchanged page ownership and no new preprocessing or storage.

### AGC-408 — Keep the same sidebar background in the compact stack

AGC-407 exposed a grouped Settings card over the Space gradient after the split collapsed. As in the AGC-404 window reference, keep the Space surface behind the list. The existing SwiftUI declarations `listStyle(.plain)` and `scrollContentBackground(.hidden)` express separate choices: no rounded card and no opaque scroll background. Use both on the one sidebar, not a custom compact view. MyPHP 3ef01b5d fixes the ignored plain style in explicit touch lists. No changes to the data source, virtualization, gestures or page lifecycle.

### AGC-409 — A single adaptive toolbar declaration

Revisit AGC-405 (Nook SidebarHeader/NavButton and Chromium vertical sidebar): keep navigation together. MyPHP 933a4f4a measures implicit toolbar symbols using scalable sidebar metrics. Remove app-level point and slot overrides; use the split environment for compact More, not a wrapper peeking at tab placement. WebKit actions depend on the page host. No new rendering or data path.

### AGC-410 — Size the face, not the hit region

Revisit Nook NavButton and the AGC-405 grouped toolbar: keep the 30 pt face and 15 pt symbol, and the 36 pt address background. Opt into the framework regular control target on the three buttons, not a different layout on each device. MyPHP 3988a8a5 owns the target, leaving the short desktop face and popover rows unchanged.

### AGC-411 — One Space switcher in the sidebar safe-area inset

Revisited AGC-298, Nook 1.7.0 `SidebarBottomBar.swift`, `SpacesList.swift` and Chromium vertical sidebar fixed actions. One geometry reader uses the window theme control height as a floor. Both modes share end controls, centered complete slots, overflow reveal, selection animation and reduced motion. Keep the visual centers of the Mac dock; a source-column inset follows it when the split collapses. Reuse MyPHP variable control targets and ScrollViewReader. No per-frame data query.

### AGC-412 — Share contextual commands instead of simulating hover

Nook 1.7.0 `SpaceContextMenu.swift` and `SpaceView.swift` distinguish commands from pointer feedback. Chromium vertical sidebar buttons group contextual actions; AGC keeps its own Space actions. Declare them once for the ellipsis and header context menu. Also use the same address actions for hover and secondary clicks/holds, preserving the active engine’s settings and validated WebKit site identity. Reuse MyPHP contextMenu (touch hold / secondary click), not another press recognizer. Keep discoverable touch menus and separate drag grips.

### AGC-413 — Compose General once in a sheet or window

As in AGC-398, Nook SettingsWindow separates the host from the selected page; Chromium iOS presents from its scene. Keep a single ordered list of language, startup, unloading and search controls. Insert capability-specific sections without returning a second form. Use the same hero with a localized summary of supported actions. Keep the native window/sheet and explicit retention approval distinct.

### AGC-414 — Fit the Library to its actual window

Nook 1.7.0 SidebarMenu/SidebarMenuTab use a fixed rail and adjacent pages. The calibrated 417 pt nominal minimum cannot be a hard floor in a smaller window. Cap it at the proposal; give each Space at most the remaining width after rail and insets. Use MyPHP ViewThatFits vertically on the bounded set of categories and keep Back outside its scroll region. Preview colors stay local; never set a scene preference from a preview. No change to page state, storage or query paths.

### AGC-415 — Keep one editor and a reachable footer

Nook 1.7.0 `SpaceThemeEditor.swift` uses a stable color plane and pucks; the Chromium vertical sidebar has no Space theme counterpart. Keep the calibrated canvas coordinate system and draft, with a single opaque hit surface instead of a synthetic parent button. ViewThatFits picks the full card or a scrolling body with the same Reset/Done footer. The full alternative must occupy its proposal (Spacer); otherwise the measured choice alternates, dropping a click and the cached grid. A texture can use an active native provider but must not autoload Chromium in an isolated host (MyPHP d2852733).

### AGC-416 — Test the integrated per-scene input path

The local MyPHP iOS series and upstream 2.3.7 both assigned event 4 to different gestures. Use the isolated SDK integration based on eda30a55, not the published 2.3.7 alone. IOS-INPUT-01 keeps all input in the originating scene and decodes pinch independently from pointer hover and wheel. This is a regression check of AGC-355, not a new browsing feature. After AGC-394, tapping New Tab repeatedly only edits one draft. Commit 15 real fixture URLs, check the overview count, and follow the fourth row by its unique host rather than an index or repeated title.

### AGC-417 — Keep a hovered command accessible under the same name

On 27.2 a real XCUI hover made the exact-label New Tab click fail. The shortcut was concatenated into the accessible name. Nook 1.7.0 `Navigation/Sidebar/SpacesSideBarView.swift` keeps a New Tab label for its palette action; Chromium `chrome/browser/ui/views/tabs/new_tab_button.cc` assigns a stable element ID. Mark just the decorative shortcut hidden from accessibility. Keep the localized button, shortcut, pointer and menu behavior. Check the exported accessibility tree, not merely the text node.

### AGC-418 — Let an iPad pointer coexist with touch targets

Nook 1.7.0 `Navigation/Sidebar/SpacesSideBarView.swift` tracks hover; `NookiOS/Chrome/FavoritesGrid.swift` separates item drops and context menus. Neither the product nor Chromium page input should infer pointer presence from an iPad device type. MyPHP UI-INPUT-02 delivers hover separately from touch presses on the native surface. Keep touch scroll, grip and menu access while pointing, permit hover on the bounded Favorites grid, and avoid parent hover updates on the virtualized overflow grid. Read touch capability once per workspace; the older development SDK exposes the same window flag on Runtime. No hardware inventory or change to web input.

### AGC-419 — Wrap the engine choices to fit the proposal

Preserve the AGC-393 first-run flow (Nook 1.7.0 `Onboarding/OnboardingView.swift`, Chromium iOS `ios/chrome/app/scene_controller.mm`). The desktop always chose a row; the touch `ViewThatFits` first candidate had no declared ideal or minimum width, so it also always won. Both clipped edge actions at 375 pt. Use one centered MyPHP FlowLayout with one set of engine IDs, letting intrinsic labels and available space set line breaks. The stage and selected engine remain product state; import remains capability-gated.

### AGC-420 — Keep the Favorite grid and its drop coordinates in sync

Nook 1.7.0 `NookTabsCore/FavoriteDropPreview.swift` models preview positions and `NookiOS/Chrome/FavoritesGrid.swift` accepts a grid drop. Retain the AGC-311/396 distinction between pointer insertion, a direct touch cell and a held scrollable tile. Share column count, pitch, tile height and gap between the drawing and drop calculations. A direct tile grip now captures its geometry with the existing ordered IDs. A changed pitch or column count invalidates that grip through release, even if the previous dimensions return. This is constant work per move, not a saved-items rescan.

### AGC-421 — One sidebar drag declaration

Nook 1.7.0 `SpacesSideBarView.swift`, `FavoritesGrid.swift` and Chromium iOS `url_drag_drop_handler.mm` distinguish local moves from URL export. `BrowserSidebarDrag` gives a hit target one owner: pointer row (also split halves/folders), grip, direct tile, or a local lift over a scrolling dock. Keep MyPHP gesture recognition, per-window validation, preview and final writes separate. No URL transfer or native computation added.

### AGC-422 — Virtualize the same Favorites viewport on both hosts

Nook 1.7.0 `NookiOS/Chrome/FavoritesGrid.swift` and Chromium iOS `url_drag_drop_handler.mm` as in AGC-421. Beyond three rows the direct LazyVStack owns scrolling. Keep desktop pointer insertion and cross-section moves, cell-local hover and touch local lifts. UI-SCROLL-04 (MyPHP 352047c6) reports lazy offsets including spacing so pointer insertion does not target the hidden first row. Saved items are already loaded; cache their sorted subset by store revision and scoped space IDs. No new fetches or native scans. Row views are bounded; the order snapshot still scales with item count.

### AGC-423 — Route General Settings through its owning workspace

Nook 1.7.0 `Nook/Components/Settings/SettingsWindow.swift` retains pane history, Chromium iOS `scene_controller.mm` presents from the current scene. MyPHP UI-PRESENT-01 (`eb35ceb9`) derives an auxiliary-window preference from size classes, independent of pointer activity. Use the same Settings request with an optional desktop scene host. Resolve once per request. Keep the singleton menu window when no browser is open, keep specialist panes explicit, and gate storage, private sessions and onboarding separately. No engine or FFI change.

### AGC-424 — Use the same action IDs for menu and keyboard

Nook 1.7.0 KeyboardShortcutManager.swift checks conflicts, while NookiOS BrowserModel+Seams leaves detection empty. As in AGC-285 use UIKit scene responders, not page detection or a global key monitor. Desktop menu, displayed hints and tablet command masks derive from BrowserShortcuts. Retain Command-J alongside the desktop Downloads default. Resolve bindings only when profile shortcuts or command scope change; after dispatch verify the tab, overlay and private scope again. IOS-KEY-COMMA (7c395205) fixes both native and PHP allowlists.

### AGC-425 — Settle the Space strip on the display clock

Nook 1.7.0 `PlatformPageView+macOS.swift`, `SpacesSideBarView.swift` and NookDesign.pageSettle couple page and dot progress. Chromium iOS `side_swipe_navigation_view.mm` handles navigation, not Space animation. Preserve the measured gesture thresholds and 0.25 s critical response. Keep one displacement/velocity sample per workspace and evaluate it in constant time against the MyPHP frame clock. Request a new native frame only while settling. A vertical gesture no longer strands the outgoing strip. Hand the position to a new horizontal swipe; clear on target replacement, occlusion or Reduce Motion. Only the phase-less wheel debounce still needs a timer. No new renderer or FFI work.

### AGC-426 — Close the new-tab draft before the underlying tab

Nook 1.7.0 `KeyboardShortcutManager.swift` excludes the command palette from closing the selected tab. Chromium iOS `key_commands_coordinator.mm` routes Close Tab to the current tab; AGC has no tab yet when composing a new one. Route menu and hardware Close Tab through the same deferred owner check. Compare selection, draft state and palette generation before dismissing or closing; explicit tab-row close remains independent. No engine work.

### AGC-427 — Count committed tabs, not New Tab actions

Recheck the AGC-381 comparison (Nook 1.7.0 TabsController.swift and Chromium iOS inactive_tabs/utils.mm): logical tabs are not mounted views. As in AGC-416/424 the persistent action and an unsubmitted draft are not rows. Submit alternating example.com and example.org URLs with distinct fragments, check the selected host and count the overview header. Cover the refused 49th action, slot reuse and foreground selection. No application, storage or engine changes. The network workload is not comparable to historic bundled-page memory samples.

### AGC-428 — Separate retired WebKit objects from UI allocations

Repeat AGC-427 and the AGC-381 HTTPS restore workload separately. Take weak references to each PHP view and page and sample the Embed host at each commit, not just at loop idle. Drop the loop variable that would itself retain the last view. The original 48 pairs must all disappear after restoration. The isolated host checks native views, delegates and stores after teardown. Neither this nor an XCTest app footprint counts WebContent memory.

### AGC-429 — Release intermediate UI trees on Close

The 48-visit test released its pages, but a headless tap retained a discarded pass even without native views. MyPHP marked uncached subtrees as reused before admitting them to the cache. In 20f4f63e only accepted entries take that path. Check the actual workspace Close action with weak references to all intermediate contexts, not a forced collection after the click. This is framework ownership, not a browser-specific cleanup timer. No public API, UI design, engine or runtime binary changes.

### AGC-430 — Separate profile isolation from the system keychain

The signed CEF probe already isolates browser data, caches, logs and the probe identity. Replacing HOME as well left a Chromium worker in defaultKeychainUI → AuthorizationCopyRights and loopback connections closed before sending requests. Use the normal login environment with the probe’s own identity. No mock keychain, change of sandbox, trust exception or prompt automation. The old timeout message captured the title after only 50 ms. Evaluate failure state at the deadline and report only fixture bit strings and flags. Keep a weak reference across draft cancellation so the check cannot extend the private page lifetime.

### AGC-431 — Isolate XCTest teardown from the browser

Use an opt-in runner control on a booted simulator. Check only iPad idiom and OS floor: no XCUIApplication, browser launch, screen interaction, network or product code. Require both xcodebuild success and a single passed test in the aggregate result; restarted empty suites are not passes. Keep the timeout, crash reporting and failure diagnostics intact. This is a test-environment check, not a product feature or a substitute for UI acceptance.

### AGC-432 — Extend the real tab workload to 25 measured cycles

Use the same AGC-429 Release build inputs (MyPHP 20f4f63e) with the existing 25-sample option. Check the aggregate result, 26 returns to the initial document, then extract the physical, absolute and peak metrics for the one TabCycles test run with xcresulttool. Compare end-of-cycle medians, not RSS or only the final delta. The AGC-308 bundled-page figures are not a control for HTTPS loads.

### AGC-433 — Limit the lifetime of tab previews to ordinary tabs in the active Space

Rechecked Nook 1.7 TabSheetRows.swift (Space-local rows) and Chromium iOS snapshot_tab_helper.mm (avoid stale results). Reuse the existing native thumbnail capture and invalidation counter. Close, sleep and resign already evict previews; now also release them on a Space switch and discard a pinned tab’s preview even if it is being captured. Saved favicons keep their separate ownership and URL checks. No image work on the PHP render path.

### AGC-434 — Distinguish Settings window reuse from application activation

Recheck AGC-423 and Nook SettingsWindow.swift pane ownership. MyPHP already calls makeKeyAndOrderFront: and requests cooperative activation. The Mac console is locked; App::isActive() and isFocused() are false for the primary window even before opening Settings. The same native focus method successfully restores a minimized window. Do not force activation or create another window. Verify the actual menu, Dock restoration and regular ownership with private and normal windows open; require the key window when active or explicitly testing focus.

### AGC-435 — Keep archive and download catalogs out of initial layout

Extend M2.4 lazy restoration (Nook DeviceState and TabsController). A window needs restored rows and one selected page, not an archive or download catalog. Use BrowserProfiles’ existing per-profile factories directly at first use. No new cache, SQLite query, engine path or native API. A virtual getter still loaded both stores because reactive binding enumerates the state with get_object_vars. Test both deferred load and first access after real layout. Measure responsiveness with XCTApplicationLaunchMetric, not network completion. Process starts may reuse OS caches.

### AGC-436 — Retain aggregate XCTest failure evidence

Separate build-for-testing from test-without-building with the same browser-free control as AGC-431. Both builds work. In 27.2 the runner again waits inside XCTestCase._waitForPendingCrashlogsIfNeeded, not a browser action. A longer timeout did not fix it. Keep aggregate JSON and report the failing test even if a retry logs a successful empty suite; preserve failing xcodebuild status. Do not suppress OS reports, restart host services, or infer causation from the locked login session.

### AGC-437 — Isolate tab churn in the PHP heap

Use a bounded headless workload with painting, accessibility, an overview and actual Close handlers but no WKWebView. Weak references distinguish discarded contexts before and after test-only collection. Measure live and reserved bytes separately; a context pending collection can hold an entire tree. Follow-up graph traversal found ListState owner and ownerContext edges, including on the last close. This is framework state ownership, not image processing or a database query. No collector change in the app.

### AGC-438 — Require hidden list trees to release before collection

A traversal of the retained contexts led through a scroll node to ListState::owner and ownerContext. The state outlives a list when the sidebar changes, and a state no longer in use still formed a cycle. MyPHP 9328a8ef weakens both lookups, retaining pass identity and the existing selection/drag contract. Enforce pre-collection release separately from eventual collection. The host remains PHP: changing ownership, not adding a native loop, is the fix.

### AGC-439 — Separate allocator, render resources and WebContent from browser footprint

Use xcresulttool and physical_absolute for one successful measured run, rejecting unrelated tests or missing samples. Two disposable 26.0 Release builds sampled PHP counters and existing Metal/atlas collections once per second outside draw, without collection. Across warm-up plus three passes there was one image page, one slice, four vertex and four transform buffers, one pipeline and no shader textures or canvas targets. Glyph slots at the measured endpoints: 319/319/319 vs 323/325/326. Counts do not establish GPU byte residency. vmmap and heap failed on unavailable corpse slots (invalid right); macOS footprint worked. Sampled new WebContent processes under the same simulator parent, excluding existing PIDs. This is temporal attribution, not per-tab IDs or device-wide pressure. No product probes shipped.

### AGC-440 — Control one tab operation per memory sample

Use a fresh regular workspace per method. Prepare two committed pages and verify the second host after each measured operation and the overview count outside measurement. The overview control includes opening the menu, without taking screenshots in its measured block. Navigation commits include the keyboard, network and scheduling; this is not an isolated allocation cost. Never compare the absolute levels of different app launches as one series.

### AGC-441 — Verify the uninstrumented long-run browser after list teardown

Repeat AGC-432 with the same HTTPS interaction and no in-app sampler. The original and latest browser revisions differ beyond ListState, so use AGC-439 for a paired comparison and the longer runs for end-to-end trend only. A separate macOS footprint sample after each return matched one browser PID. First to last measured change in dirty categories: Malloc* +27,983,872 B, App-Specific Tag 11 +10,584,064 B and WebKit Malloc +196,608 B. These are not additive object attribution or proof of a leak. Next isolate live native allocations versus allocator retention, keeping process and app data isolated. Do not add periodic GC or a platform-specific UI branch.

### AGC-442 — Verify the adaptive 2.3.9 integration, not the stock version number

Use MyPHP 7964d8ea (9328a8ef + published a8d517fb), not the global CLI or stock 2.3.9. The latter failed 6/12 browser test files on missing navigationSplitViewCollapsed despite clean analysis. The integration takes upstream weak ListState ownership and live-node drag selection, keeps the same-frame memo repair and all adaptive and WebKit extensions. No duplicate layout, engine or identity changes. The upstream performance work is already native where needed; no browser-side cache or PHP image loops.

The three 1734×1546 Mac shell comparisons against AGC-441 each differ in exactly 169 pixels in x=260–282, y=325–346 of the Favorites hint. Reverting just glyph origin rounding in an isolated control restored three byte-identical captures. Keep upstream subpixel normalization. This is not exact pixel parity or a physical keyboard check. Signed private, saved and Spaces CEF session/restart probes passed. Both iPad runtimes passed the independent 48-visit Embed checks. The 27.2 no-app XCTest still timed out at teardown. On 26.0 a SpringBoard interruption spoiled the first batch; repeated rotation requests left the window at 1032 pt, and one post-reboot setup hit a transient 516 pt window. Rechecked the same installed binary without weakening assertions: all seven cases passed across runs, including the three-case recovery suite. Split width 1032 → 1376, combined panes 742 → 1086, divider +100 pt and close passed.

### AGC-443 — Compare application memory independently of frame work

Reused the verified AGC-442 simulator executable (compared before each invocation). Browser source and tab cycle unchanged from AGC-441. The first two attempts were interrupted after 2 and 24 completed passes including warm-up: repeated 60 s animation waits, with the runner in waitForQuiescenceIncludingAnimationsIdle. The second app still replied to main-loop idle requests. Discarded both series. One independent invocation passed 26 consecutive returns without any idle warning, under the same XCTest configuration. External footprint samples tracked a single browser PID per run. Aggregate Malloc dirty change +33,292,288 B vs +27,983,872 B before. Category sizes cannot identify a retaining object.

A/B, B/A, A/B host runs (9328a8ef vs 7964d8ea; 2089 checks per run) give three-run medians in ms: iPad Favorites 3.66 → 3.55, desktop 3.59 → 3.40, Space settle 2.26 → 2.19, 48 tabs at 1032 pt 5.52 → 5.41. Those modest headless changes and zero objects collected by the explicit post-warm-up heap probes do not establish native stability. Keep the integration for its compatibility and rendering changes, not as a fix for physical growth.

### AGC-444 — Distinguish destroyed native views from retained PHP pages

The AGC-437 headless heap probe does not instantiate WebKit. The AGC-428 Embed tests forced cyclic collection before checking their weak references, so they proved eventual release only. Removing the collection exposed retention on 27.2: the sleep check failed, then the fixture watchdog fired. In a separate 26.0 diagnostic executable the native registry, weak WKWebView, delegate, send block and content controller counts returned to one, not 111. The PHP Page–WebView pair and backend wire closures survived instead. Fix the ownership graph inside MyPHP (96153ff8), not with a browser timer or a new native API. Test both retirement and restoration without collector calls. No new product feature, UI change or database path.

### AGC-445 — Separate UIKit input churn, native allocation and WebKit ownership

Separate disposable 26.0 Release processes used the same native 1 Hz sampler in three XCTest controls. The new controls dismiss the new-tab palette without a commit, either empty or after typing the same address as AddClose. Keep keyboard, panel removal, active host and final count assertions. Both draft runs made only the two setup WebViews. Final launcher string copy/free counts (AddClose, empty, typed) 195/195, 41/41, 139/139; web messages 63/63, 14/14, 14/14 delivered and freed, no evaluation backlog. These cover the exercised paths, not arbitrary FFI operations.

Other diagnostic launches used task_vm_info, malloc_zone_statistics and weak native observers. After 110 closes only the survivor, its delegate, send block, controller and shared store remained. A synthetic UI run initially selected a row, which mounted WebKit, so use background rows and assert no extra mounts. A 250 ms local document check was unreliable; await didFinishLoad instead. First to tenth return changes (physical / malloc in-use MB): UI rows +0.44/+0.18, bundled pages +2.93/+0.97, direct HTTPS +4.11/+1.11, HTTPS with overview +5.49/+0.76, draft-only +7.36/+1.17. Test-only allocator relief plus one second idle reduced draft footprint 10.94 MB, not bytes in use. Not proof of an allocator leak, nor a reason to force collection or pressure relief in production.

### AGC-446 — Avoid refreshing a dismissed input session

AGC-445 isolated a path independent of page creation. In MyPHP 96153ff8 the address field sent traits and document updates, then requested dismissal. Two queued refreshes could still reach the outgoing responder before endEditing. MyPHP e3207ccc keeps the state updates and guards only the refreshes. No browser workarounds or changes to text entry. In a diagnostic A/B/B/A sequence (55 empty drafts per process), each guarded run skipped 110 outgoing refresh paths. Mean settled native in-use bytes 39968960 → 39528160 and physical 116100588 → 112651804, but growth across batches 1–5 varied and was not consistently lower. Do not infer a memory trend from these four launches.

### AGC-447 — Measure lifetime fixes on the full HTTPS loop

Run the same uninstrumented Release executable as AGC-446, verifying its bytes against the installed executable. A single XCTest process returned to the original document 26 times; independently sample macOS footprint at each endpoint. The first-to-last dirty change in App-Specific Tag 11 fell from +9,551,872 to +1,064,960 B; do not equate this category with the PHP heap. Malloc categories still grew +32,997,376 B (previously +33,292,288). CoreAnimation increased by 6,635,520 B vs −425,984 B previously, requiring independent characterization. Track this separately instead of inferring a fix from the lower aggregate. No pressure-relief calls, forced GC or diagnostic sampler in the production path.

### AGC-448 — Retain one input-document refresh after the CoreAnimation control

The first three Home/return cycles of AGC-446 used 294912, 589824 and 884736 B more CoreAnimation dirty memory than the pre-change control. With the callback fix alone, repeated endpoints remained in the old range; disabling only the duplicate trait refresh also returned to 81920/507904/81920 B. Empty drafts alone did not reproduce the same per-round staircase. These are category observations, not a layer census. MyPHP 7e191641 keeps the outgoing document update before endEditing. After the temporary runtime headers expired, two diagnostic builds failed (zend_config.h and build-defs.h). Restored generated header inputs in an isolated copy using the source configure rule and matching 8.5.12 simulator metadata. Verified the same PHP and libffi archives. No change to release assets or the global SDK.

### AGC-449 — Reject incomplete final memory series and separate the short control

Do not promote AGC-447 to the final release gate: its launcher suppresses both outgoing refreshes. On the corrected 7e191641 launcher, two attempts stopped on repeated 60 s XCTest animation waits after 14 and 7 complete returns including warm-up. Stack samples show waitForQuiescenceIncludingAnimationsIdle. After reboot two more failed the keyboard assertion after warm-up; UIKit logged a hardware keyboard and minimized state. A further attempt hit the same animation wait. The report rejected all five. No altered test assertions, combined runs or inferred XCTest values. External footprint after each return is separate evidence. For the same first 13 post-warm-up observations, the previous CoreAnimation dirty category went 1146880 → 4685824 B; corrected build 557056 → 114688 B. Malloc groups still grew by 15155200 B. No attribution to a particular allocation from category totals.

### AGC-450 — Drive a real simulator workspace without the XCTest idle barrier

Nook 1.7.0 Packages/NookWeb/Sources/NookWeb/TabsController.swift separates window and tab ownership; Chromium new_tab_button.cc delegates to a command. Neither supplies a MyPHP memory harness. Exercise product commands with the regular MyPHP renderer and WKWebView, not a parallel model. The temporary project changes only the profile directory and startup driver. It must preserve the same initial view, activate 11 distinct HTTPS pages per round, render between checkpoints and drop their PHP wrappers without explicit GC. The host checks a single PID, ordered samples, a distinct completion marker and restoration of the original executable. This is not a keyboard event, Home cycle or replacement for testTabCycles.

### AGC-451 — Sample allocator usage and dirty regions separately

A simulator-only native source under the MyPHP ios/native contract reads task_vm_info and malloc_zone_statistics into a fixed caller-owned FFI buffer. Host footprint snapshots target the launch PID and are acknowledged before the next operation. The initial file predicate waited for a framework notification that external file writes do not send; switched to a bounded 50 ms sleep loop. VM categories can be absent, and their dirty bytes are neither live sizes nor additive to size_in_use. No zone enumeration while UIKit allocates, no malloc relief.

### AGC-452 — Measure text caches across marked input and submission

Read Native/TextEngine.php (ctFont by style, fontOf by pointer), Native/CoreText.php (adopt by CFHash), Text/System.php (layout age/limit) and the iOS launcher (takeDocument, setMarkedText, insertText). Count cache entries only at checkpoints; private cache names are tied to the test SDK and never used by product code. Test the real UITextInput implementation on the active Metal view with a weak previous editor, replace a marked prefix, verify the browser draft before navigating and require the editor to be inactive with no marked range on return. Do not drive a WK content view. A synthetic composition is not a system keyboard or an actual IME.

### AGC-453 — Require scene reactivation and natural idle recovery

Drive another simulator app (Settings, without changing preferences), then request the original bundle by ID. Do not infer activation from simctl: sample this scene’s background and activation notifications on the UI thread and verify the original PID. The first fixed 0.8 s delay was too short; wait for the matching activation count before settling. Use a unique temporary profile and remove it after termination. Idle samples at 60 and 300 seconds share a monotonic origin and may reuse the last rendered frame. No cache purge or memory warning is injected.

### AGC-454 — Compare uninterrupted simulator input soaks, not isolated endpoints

The reporter accepts exactly 51 full/return pairs on one PID, input mode, measured frames, warm-up, scene transitions, 60/300 s checks, recovery and completion. Compare returns 1 through 50 separately per run, not the largest sampled full or the XCTest metric. Both simulators ran concurrently on one Mac with the same launcher sources (7e191641), but not the same OS, simulated iPad model or allocator. On 26.0, malloc reported +1942318 blocks and +32739856 B in use, with Nano and Tiny dirty +15564800/+12795904 B. After five minutes, physical was only 196608 B below the last return. On 27.2, +605 blocks and +338928 B in use, no sustained physical climb in this run. Static primary/native/run font counts 5/21/14, glyph slots ending at 223, no atlas resets or GC collections on either. Do not infer the allocation site, clear caches, or treat the discrepancy as an OS-only effect. A separate stack-logging experiment distorted the counters and malloc_history could not obtain DYLD info; excluded. Original apps restored, binary hashes and signatures verified.

### AGC-455 — Profile from launch, not a mid-flight heap enumeration

Instruments Allocations on a disposable 26.0 simulator: attaching after WebKit startup left the attach thread in JavaScriptCore zone enumeration and gave a single unusable row. Use Xcode 27.3 xctrace record --launch with bundle ID, the simulator fixture environment and the full --show-recording-options JSON (a partial override was rejected); set Allocations.discardEventsForFreedMemory for a live-set investigation. Export the Allocations List detail, not a data schema. Do not distribute raw traces. A standalone launch without the driver handshake stopped at the first return. With acknowledgements, four rounds including warm-up completed, followed by idle. The exported 19–44 s cohort retained 2852 non-VM rows, 386064 B, including 41 UIKit prompt bubbles. Across the entire capture, 44 prompt allocations included keyboard input reload and another 44 did not. One path followed selection notification during marked input. This small group does not explain two million blocks. The exporter and malloc counters measure different populations; never scale up the trace to infer an allocation site.

### AGC-456 — Do not equate allocator block counters with leaked objects

Both 16 and 1024 byte probes pointed at the same default zone. Sample malloc_default_zone directly beside the total; never add the two. A separate 26.0 process inspection saw MallocHelperZone blocks rise 53302→154073 while the reported bytes went 33505072→33915952. The counter does not identify a live object population. In a launch-only diagnostic disabling Nano on 26.0 (absent category verified), the all-zone block delta across four input cycles after warm-up shrank from +139200 to +8766. The accompanying task delta did not improve (+5.10→+10.80 MB); no allocator override in any build or shell profile. Differences in the runtime, device and active keyboard preclude an OS attribution.

### AGC-457 — Separate redraw, draft, navigation and scene churn

Run the same launch and return protocol with one real committed document. Alternate two sidebar titles 330 times per render round; cancel eleven marked drafts without navigating; compare no operation and background-only, then direct navigation. There is no claim that these timings are additive or pure GPU timings. Both simulators showed full software keyboards during this draft run. The earlier AGC-454 run did not control their presentation. In a separate 27.2 launch-time Allocations recording, of 1534896 non-VM live bytes born from 24 to <59 s, 1440512 had Keyboard in their stack (including UIInput and hosted scene updates), 9392 WebKit and 1856 MTL. Subsets overlap. This is a lead for a UIKit control, not proof the product owns those objects.

### AGC-458 — Use an independent UIKit and WKWebView process as a control

The simulator-only --uikit fixture links a different executable against public UIKit, Foundation and WebKit APIs using the staged identity and resources. No PHP runtime, MyPHP renderer, shared state, browser profile, browsing UI or custom responder. The field exercises the same web-search traits, marked prefix, commit and dismissal cadence with a nonpersistent WKWebView. A separate direct mode verifies URL, title, view release via a weak table and the original surviving document. These are controls, not a product implementation. Tag traces separately and do not admit them to product reports. Native-only growth means the phenomenon does not require MyPHP; it does not rule out additional application allocations.

### AGC-459 — Compare 50 rounds with keyboard frame evidence and explicit direct controls

The earlier AGC-454 captures did not log keyboard presentation. Do not infer that 27.2 cannot reproduce this growth. Record UIKit did-show count and min/max end-frame height in simulator-only probes. Direct reports require no shows and a separate mode, and never accept standalone UIKit. Native marked input includes editing, keyboard presentation and extra rendering, so deltas are not a cost per keyboard. The host saw 1122/1681 notifications on 26.0/27.2 (460–498/367–403 pt) and zero in both direct controls. In additional matched 33-operation foreground runs, native-only vs product showed 33 vs 66/97 notifications. But 27.2 malloc used from warm-up grew by 3408368 B vs 3410304 B respectively: extra notifications are not evidence of additional keyboard sessions or the cause of the retained memory. Do not remove the final document refresh again (AGC-448), force GC or override allocator settings. Both input series remained elevated after five minutes. No safe production fix established.

### AGC-460 — Order keyboard notifications against the outgoing document

In a disposable copy of the 7e191641 launcher, log monotonic event order at the ensure-keyboard become request, document reload, endEditing call site and public UIKit notifications. Do not infer scene ownership from the current FFI host outside an FFI call. In 22 input commits per simulator there were exactly 22 become requests, 22 document reloads on exit, no trait reload and 22 end requests. All 22 shorter 460 pt shows (26.0) and all 42 shorter 367 pt shows (27.2) arrived after end was requested and before the matching hide. The first 403 pt completion also arrived late on 27.2. This is a notification sequence, not repeated app requests to present the keyboard. No launcher tracing in the product.

### Merge the desktop PiP updates without replacing the shared workspace

The desktop PiP and adaptive workspace branches both used AGC-416/417; their development-log entries record separate work. MyPHP `65b40867` integrates `1556278f` and the codecs-8 CEF pin with `7e191641`. Use the upstream split query backed by the existing Context placement, not a second browser breakpoint; keep window input, size classes and utility-window choice. The CEF SDK FFI probe and 706 targeted MyPHP checks passed. Browser checks: 2,167; analysis: 156 product and 116 iPad staging files. The macOS shell's three 2× captures match AGC-459 byte for byte. These checks do not replace a signed real-site PiP test or the iPad hardware gates.

### AGC-461 — Vary native focus sessions without changing the browser responder

Nook `ccee7362`, `NookiOS/Chrome/AddressField.swift`, uses SwiftUI focus and a web-search field with Go and disabled correction; it does not manage repeated UIKit input-view reloads. Keep the browser's public input behavior. The standalone UIKit control keeps one WKWebView and completes eleven marked edits per round: `draft` focuses for each edit, `held` keeps one focus session for all eleven edits, and `reload` deliberately refreshes the input view before each dismissal. Verify the operations, not just notification counts; `direct` must record neither focus nor notifications. Compare each mode within each simulator. A short, single run is not a causal breakdown or a device memory plateau. With the integrated build, each of the eight controls ran four measured rounds after warm-up in one process. These are first-to-last measured return deltas, not warm-up deltas or peak memory:

| UIKit control | Sessions / explicit reloads, including warm-up | Did-show 26.0 / 27.2 | Physical delta B, 26.0 / 27.2 | Malloc used delta B, 26.0 / 27.2 |
|---|---:|---:|---:|---:|
| Repeated focus (`draft`) | 55 / 0 | 55 / 55 | +737304 / +3227648 | +139520 / +4524032 |
| Held focus (`held`) | 5 / 0 | 5 / 5 | +1589248 / +98304 | +50976 / +378672 |
| Explicit reload (`reload`) | 55 / 55 | 110 / 165 | +3244080 / +2949120 | +434896 / +4668896 |
| Direct navigation | 0 / 0 | 0 / 0 | +983136 / +81920 | +457920 / +318512 |

On 27.2, repeated focus raised malloc used much more than held focus with the same 55 edits. Explicit reloads produced more shows without materially separating the two repeated-focus malloc samples. On 26.0, held focus did not reduce physical growth relative to draft. This supports investigating session churn rather than treating notification count as a memory metric.

Keep the final document refresh in MyPHP. Disposable launcher tests that deferred keyboard traits, bypassed text/selection notifications or temporarily changed document traits did not reliably eliminate the short-frame shows. Resigning before the final refresh removed those shows but replicated the 26.0 CoreAnimation staircase. In a separate untraced simulator comparison, the baseline and early-resign candidate each completed warm-up and five measured rounds with the same HTTPS and background workload; the 26.0 candidate reached 3,031,040 B CoreAnimation dirty, versus a flat 81,920 B baseline. Malloc used did not improve on either runtime. Do not merge the prototype, force GC or suppress notifications to obtain a lower count.

### AGC-462 — Automate the physical-input comparison without a private event driver

Nook `ccee7362`'s `NookiOS/Chrome/AddressField.swift` remains the interaction reference; the SwiftUI field binds focus and uses the platform keyboard. It is not a profiling runner. The first 27.3.1 physical capture was deliberately treated as exploratory: mismatched human timestamps and no usable VM snapshots. The timed probe stages the existing AGC workspace, one fixed HTTPS page, and the same native `UITextInput` calls on both arms. It does not dispatch private touch events, drive websites, or install an XCTest runner. UIKit did-show/did-hide transitions for a docked keyboard are coalesced independently of duplicate notifications; the final return must be closed in both arms. Read `TASK_VM_INFO` for the process's own footprint, use monotonic app checkpoints for cadence and include wall-clock anchors for an optional separate trace. The staged diagnostic app alone exports the probes and ignores the product profile directory. It keeps the app identity, does not force reclaiming memory, and is not a TestFlight package.

### AGC-463 — Trust completed checkpoints, not the console transport

The Air ran `89e60fb` on an iPad mini (A20 Pro), 27.3.1 (24C101). Revalidate both 35-row sequences in separate processes with the stock verifier. The held/churn physical differences from their own baselines were +5980160/+8634368 B at the first matched return, +1589248/+1572864 B after 30 s, and +5750784/+5767168 B after 60 s. The 60 s malloc-used deltas were +137168/+1370768 B. The two arms were untraced and used the same signed binary, reinstalled between arms after recovery. Do not compare held-keyboard intermediate samples to closed churn samples, infer a process-memory plateau, or attribute the residual allocator bytes to a subsystem without instrumentation.

A's last checkpoint and `done` were present before PHP `App::exit()` unwound the iOS UI callback. The launcher stopped PHP after the bailout but CoreDevice's console still waited; Air recovered both completed evidence files without loosening any check. The test-only fixture now publishes its terminal JSONL with an atomic rename and schedules normal process termination on the UIKit queue after returning from PHP. Launch by bundle ID without `--console` and retrieve only completed evidence after the measured window, with bounded retries. No change to the product responder, signing, or MyPHP shutdown semantics. Existing evidence still verifies unchanged.

### AGC-464 — Qualify repeated tab retirement separately from keyboard churn

Nook `ccee7362` (`NookiOS/BrowserModel+Seams.swift`) keeps one WebKit view per session and separates session ownership from view mounting. Follow those lifecycle distinctions, not a copied view. No equivalent physical soak driver there; reuse the AGC HTTPS workload and native UIKit scene notifications. The driver takes the existing direct-navigation path so the physical follow-up measures WebKit tab creation and retirement without repeating the keyboard experiment. Assert twelve real committed views before the scene round trip, then the same original document/view and one surviving PHP page/wrapper without forcing collection. The host launches Settings and reactivates the browser without relaunch flags; only the native background/active sequence qualifies. This is not device-wide pressure or a performance refresh-rate test.

A confirmed gate is one uninterrupted 25-round series plus warm-up, at least 60 seconds per round, then natural 60/300-second idle samples. A separate three-round smoke uses 3/8-second holds and cannot qualify the long-run gate. The final return handshake starts the idle clock after the last host transfer, and CoreDevice is left alone until after the five-minute checkpoint. Poll atomic markers for scene handoffs, then copy one atomic terminal trace; never depend on a console attachment. The staged bundle alone enables probes and uses new temporary data. Simulator `simctl` and physical `devicectl` transport are deliberately explicit; neither is used as a fallback for the other.

### AGC-465 — An acknowledgement can be readable before CoreDevice returns

On 27.3.1 the original app logged `idleStart` after consuming the `3-return` acknowledgement, but `devicectl device copy to` reported the receiving file missing while the sending file still existed. The original receiver unlinked the file as soon as it saw it. The nine records up to `idleStart` confirm 44 closes and four real scene returns, not an idle or workload pass. This was not a Settings launch failure.

Timed acknowledgements are immutable, scoped by the random run ID and unique checkpoint. Require the complete `resume` line, never delete the timed file while a sender may still examine it, and continue to fail on a nonzero transport status. Legacy simulator-only acknowledgements can still be consumed; their sender does not check the destination after writing. No profile cleanup, test threshold or application lifecycle changes. Verify the race by delaying the simulator sender's destination check until `idleStart`: the unmodified fixture removes the file before that check, whereas the fixed fixture must wait for a complete payload and leave it readable after waking. This reproduces the race, not the physical CoreDevice implementation.

### AGC-466 — Distinguish early steps, late variation, and idle recovery on hardware

Air's completed 27.3.1 runs use `f4ea0f4` / MyPHP `65b40867`, the same iPad mini and signed package, separate processes, and no Instruments. The first attempt finished the smoke in-app but supplied a directory to an additional host-side `verify` invocation; the delivered short and long traces came from new directories. The original verifier passes both, and independently regenerated summaries match the delivered ones byte for byte. The acknowledgement transfer no longer failed in the smoke or the 25-round workload. The original normal package was restored.

Compare the same one-tab return checkpoints. Physical footprint steps up from 163.78 MiB on round 2 to 177.27 on round 3, briefly reaches 194.77 on return 6, then varies between 177.99 and 182.77 across the last ten; return 25 minus return 16 is only 16384 B. Warm-up to final return is still +18923520 B. After 60/300 seconds idle the process measured 186714168/186419256 B; after the last scene return it rose to 190351416 B. Do not fold those different states into a leak slope. The sampled 201.91 MiB peak held twelve tabs. In the same process after returning to one page, allocator-used bytes rose 305856 B over warm-up and PHP used bytes rose 78152 B; PHP's reserved capacity was 33554432 B and the GC collected counter did not change. These counters overlap and do not attribute the rest of the footprint. This accepts the 27.3.1 direct HTTPS workload and confirms the transfer fix; it does not qualify other runtimes, sustained memory pressure, independent WebContent memory or the long XCTest/human-input gate.

### AGC-467 — Exercise daily browsing in the ordinary Release bundle

Nook `ccee7362` places native focus, web-search keyboard and submit in `NookiOS/Chrome/AddressField.swift` and native history commands in `NookiOS/Chrome/BottomBar.swift`. Use the existing AGC controls and committed WebKit pages, not a test-only route. Split the external keyword result case from the navigation/restoration case so a provider failure cannot erase local UI evidence. The first search run reached the IANA reserved-domains article; its assertion had expected a link on the examples index. Observe the IANA origin and real heading instead, with the existing cross-site link review left intact. Reload is observable because it resets Selenium's transient DOM change; resuming from Home must preserve that live edit, and cold restoring the selected and second tabs must not restore it. AX can report the restored link while the browser still shows Stop and WebKit has not painted. Wait for the settled toolbar and a hit-testable document before taking the restored screenshot.

Fresh disposable simulators and the signed normal Release bundle on 26.0 passed both cases. 27.2 met the visible end checkpoints, but did not pass its XCTest runner. A separate no-browser control reproducibly hung in teardown, where the sampled runner and the product search runner were both waiting in `XCTCrashLogTracker.waitForPendingCrashlogs`. Retain the `.xcresult` and distinct checkpoint evidence, and do not count a successful empty retry or a timed-out suite as passed. This does not establish a physical keyboard, whole-network or device restore gate.

### AGC-418 — Copy an image, not its address

[Nook WebContextMenu.swift at 861b0df](https://github.com/nook-browser/Nook/blob/861b0dfeccdd27bbe922fcd62cd2f18e28337dbb/Nook/Utils/WebKit/WebContextMenu.swift) delegates image copy to WebKit’s existing menu item instead of its URL clipboard path. [Chromium 158 RenderViewContextMenu](https://github.com/chromium/chromium/blob/158.0.8127.108/chrome/browser/renderer_context_menu/render_view_context_menu.cc) places Copy Image after Save Image As and gates it on image contents. Keep the existing native menu and its security rules; MyPHP CEF-56 owns bitmap copy and uses the current browser’s CEF image loader for embedded Alloy, where the stock command is absent. No service, tab-state change, database or PHP bridge. The real 2× macOS menu screenshot and accessibility tree match the supplied Chrome screenshot’s first four labels and order. AppKit still owns font, row spacing and material; Google Lens and Chrome extension rows were not added, and this does not claim pixel parity. The Alloy loader may re-request the source. iPadOS keeps its existing WebKit menu.

### AGC-419 — Multicolor is the bundled app icon

[Nook’s icon application](https://github.com/nook-browser/Nook/blob/861b0dfeccdd27bbe922fcd62cd2f18e28337dbb/App/AppIcon%2BApply.swift) distinguishes the bundle icon from a saved Dock override; [Chromium’s macOS Info.plist](https://github.com/chromium/chromium/blob/158.0.8127.108/chrome/app/app-Info.plist) also points to a bundled icon. Keep AGC’s existing artwork and unchanged app identity. The root `myphp.json` chooses Multicolor for all packages, the preferences default matches it, and macOS applies a runtime override only for a saved alternative. No preference migration can safely distinguish a stored default from a deliberate Gradient choice, so neither is overwritten. The existing iPad staging rule strips the Mac shadow and gives the same artwork an opaque white field for the system mask. The `b7520cc` integration preserved the existing iPad qualification track: with MyPHP `65b40867`, the signed iPadOS 26.0 simulator showed the Multicolor icon and launched from it. Headless and staging checks passed. This did not change the MyPHP checkout or reverify macOS clipboard behavior with CEF-56.

### AGC-469 — Adopt CEF-56 without replacing the mobile integration

AGC-418 initially imported the product documentation, before the framework change was visible on `origin/main`. Merge `faa5f5e9` into the isolated integration, now `ac5ffbb0`; do not reset the developer's separate worktree. CEF-56 changes the macOS host, localized menu labels and tests, not the codecs-8 archive or iPad launcher. Existing mobile and declarative tests still pass. The signed smoke host compiled and rendered independent pages, but its shutdown watchdog fired with both the older integration and the new one. That does not establish a clipboard or clean-shutdown pass on this machine; the upstream clipboard evidence remains distinct.

### AGC-470 — Open web links in the Space displaying the Favorite

[Nook `TabsController+Intents.swift` at 61503d7](https://github.com/nook-browser/Nook/blob/61503d78fc106fed437c6450de2558469946a2fc/Packages/NookWeb/Sources/NookWeb/TabsController%2BIntents.swift) places links from Favorites in the window’s current Space rather than nesting children under the Favorite. [Chromium `browser_navigator.cc`](https://github.com/chromium/chromium/blob/main/chrome/browser/ui/navigator/browser_navigator.cc) uses the target window’s tab strip and disposition to decide activation. CEF provides the disposition, not AGC’s Space. A Favorite shared within one profile can stay live and keep its stored Space while another Space displays it. Using that stored Space for the new ordinary tab made `selectionChanged()` correctly reject the now off-Space selection, leaving the viewport empty even after the page loaded.

Place only the new ordinary tab in the current Space after the existing active-source check. The Favorite stays shared across the profile’s Spaces: opening it from either Space reuses the same live page without moving the Favorite or switching the displayed Space. Keep the original disposition and profile and popup policies unchanged. The signed `saved` lifecycle checks the shared page’s identity and injects the existing Page event, then waits for real loopback CEF loads to distinguish missing selection from load failure.

### AGC-471 — An ordinary click opens Peek, not a new sidebar tab

[Arc’s Peek introduction](https://www.linkedin.com/pulse/arc-windows-deck-peek-the-browser-company-57qpe) keeps the Favorite or pin underneath a closeable preview. [Nook at 61503d7](https://github.com/nook-browser/Nook/blob/61503d78fc106fed437c6450de2558469946a2fc/Packages/NookWeb/Sources/NookWeb/PageSession%2BUIDelegate.swift) decides after special sign-in handling; its detached page is outside the tab tree and belongs to the source window and profile. [Chromium’s navigator](https://github.com/chromium/chromium/blob/main/chrome/browser/ui/navigator/browser_navigator.cc) describes foreground/background tab placement but has no Peek. CEF uses the same foreground disposition for an ordinary `_blank` and an explicit foreground chord; MyPHP CEF-57 adds a native AppKit input hint rather than reproducing mouse state in PHP or injecting a script into pages.

Reuse AGC’s closeable Peek and the current page’s context for ordinary new-tab links from Favorites/pins; only explicit tab requests take the AGC-470 placement path. Preserve native popup/sign-in policy, validate and sanitize the preview URL, and keep the app’s top-level block decision. This repairs the new-tab callback, not Nook’s separate same-frame cross-site rule. The existing AGC overlay was retained; no claim of Arc pixel or animation parity. The real macOS fixture confirms actual drawing and dismissal; iPadOS is unchanged.

### AGC-472 — Put the Peek page inside the workspace

[Nook `PeekOverlayView.swift` at 61503d7](https://github.com/nook-browser/Nook/blob/61503d78fc106fed437c6450de2558469946a2fc/Nook/Components/Peek/PeekOverlayView.swift) keeps the detached page outside the tab tree, centered in the available browsing area with action buttons outside the web surface. It groups its buttons on the left and puts a site label above the card. Chromium has no equivalent UI; keep the AGC-471 CEF route. The supplied Arc screenshot, not Nook's visual defaults, is the appearance reference: no browser header, roughly 82% of the underlying page width and 96% of window height, three separate approximately 32 pt dark circles at a 40 pt vertical pitch on the right. The image does not establish an Arc build number, exact typeface weights, transitions or material values.

Attach the overlay to the existing detail rather than subtracting a sidebar width from window coordinates. Keep the real source WebView mounted and dim only its pane. The preview has a 12 pt vertical inset, an 8 pt radius, a 12 pt rail gap, a 14 pt medium-weight system glyph and existing localized labels. A narrow detail leaves room for the same rail by narrowing the preview. Layout with padding makes hit rectangles agree with the CEF surface; measuring an earlier paint-offset design returned unshifted headless bounds. The 1200×720 pt signed 2× fixture rendered about 757×696 pt of preview over a 924 pt page and retained the sidebar and visible original page on either side. Close keeps the source selected, sidebar selection retires that source's Peek, and Expand opens the preview's committed URL in a foreground tab instead of retitling the Favorite. Expansion still uses the existing new-tab load path; no live-view transfer or Arc animation is claimed.

### AGC-473 — Grow Peek from the click

[Nook `PeekOverlayView.swift` at 61503d7](https://github.com/nook-browser/Nook/blob/61503d78fc106fed437c6450de2558469946a2fc/Nook/Components/Peek/PeekOverlayView.swift) uses a centered scale/fade. Chromium's tab dispositions do not specify a Peek UI. Use [published frame measurements of Arc 1.171](https://github.com/VictorKildahl/cra/blob/main/docs/arc-reverse-engineering.md#peek-grows-out-of-the-link-arc-1171-6-nov-2026-github-204-offline-arc) for this motion: ease out the center and width over 205 ms, delay height by 12 ms and ease it out over 210 ms. Start fading the controls on the moving trailing corner around 65 ms. This uses AGC-472's resting geometry. Reduce Motion shows the resting page immediately.

Sample the screen pointer once at delivery of the native ordinary-click hint, before deferring tab routing; only a point in the source window is used. Convert by that window's trailing edge, so the sidebar can stay out of the motion. The 56×28 pt neutral plate is an approximation around the pointer, not a screenshot or DOM measurement of the link. The single short MyPHP `TimelineView` uses the display clock and releases at 222 ms from appearance; one generation-guarded deadline settles it. CEF loads in parallel and mounts at its final size only, preserving the source and avoiding resize-driven Chromium reflow each frame. A late renderer event or deadline cannot change a replacement Peek. No timer loop, browser script, or source-page readback. Closing stays immediate rather than suggesting a matched reverse transition without a real link image.

Verification: macOS 27.3 signed loopback window, ScreenCaptureKit restricted to its PID/window. In an approximately 60 fps capture the plate grew from the clicked side toward center and was about 292×152 pt in a midframe; the real colored CEF document replaced it once at rest after approximately 0.23 s from the first coherent motion frame. Physical-style posted clicks verified Close and the modifier dispositions. The first recorder attempt needed AppKit initialization and one run could not verify foreground focus; the separate pointer-only fixture again waited for CEF at quit. Both normal signed `saved` phases released all handles; focused deterministic tests checked both axis phases, Reduce Motion and resting geometry. The Arc motion timing is a published reference, not a new same-machine Arc capture or a parity claim.

### AGC-474 — Let Chromium decide whether a moving press is still a click

Retain AGC-471’s Peek routing and AGC-472/473’s view and motion. Nook 61503d7’s `PageSession+Navigation.swift` uses WebKit's link decision rather than treating every pointer movement as a canceled click. [Chromium 158 `mouse_event_manager.cc`](https://github.com/chromium/chromium/blob/158.0.8127.108/third_party/blink/renderer/core/input/mouse_event_manager.cc) already applies its own drag threshold before invalidating a click. In the signed fixture, after a successful Peek and close, an injected 1 pt move between press and release still opened the link in Chromium, but MyPHP reset its AppKit click hint on the dragged sample. The ordinary link was then incorrectly dispatched as a foreground tab.

CEF-58 leaves drag samples to Chromium, while retaining the same-page press/release, modifier, gesture and foreground checks. Do not add a second pixel threshold to PHP or override `Command+Shift`. A real click fixture checked four opens and closures of the same link, and both modifier paths with the same pointer movement. The packaged lifecycle test additionally verifies a fresh CEF view on reopen and unchanged tab count and Favorite identity.

### AGC-475 — Keep a hidden Peek alive when switching tabs

[Nook `PeekManager.swift` at 61503d7](https://github.com/nook-browser/Nook/blob/61503d78fc106fed437c6450de2558469946a2fc/Nook/Managers/PeekManager/PeekManager.swift) gives its detached page one window and one initiating tab; explicit dismissal ends the page rather than persisting a copy. [Public Arc 1.172.1 evidence](https://github.com/crabrowser/cra/issues/242) distinguishes switching tabs (hide and resume the same page at its prior scroll position) from dismissal. Do not assume that Arc reuses an explicitly closed preview. Chromium's own cached resources do not preserve a live document across separate CEF views. In AGC's pre-change loopback control a cacheable HTML/CSS pair generated one request each but two document executions after Close and a second click. With no-store HTML it generated two HTML requests, still one cacheable CSS request and two document executions.

Use a single window-local slot: either its visible Peek or one parked, settled Peek muted until reselected. The native window already hides an unmounted WebView; keep its live CEF instance and reattach the same view, not a screenshot, fetch or replay, and skip the intro motion when reselecting the opener. Require the same live source view, document, Space and profile. Close, replacing a Peek, source navigation/close/unload/transfer, Space change, pressure and window close release the slot. A parked page does not cross into another window or private context and is never serialized; an unfinished Peek still closes when switching tabs. This is tab-switch retention, not a policy that overrides HTTP cache headers or keeps explicitly closed pages alive.

Verification on macOS arm64 with MyPHP `ac5ffbb0` plus local CEF-57/58 changes: the isolated no-store fixture observed the same native page surface show, hide and show again, with one HTML request and one document execution. Clicking × and clicking the link again produced a second request and execution. Both signed saved phases passed, including a navigated Peek URL, mute state, and pressure release. The tab-switch harness invokes the product's selection, not a physical sidebar click.

### AGC-476 — The Library, Space marks and plus on the desktop dock

[Current Nook `SidebarBottomBar.swift` at 61503d7](https://github.com/nook-browser/Nook/blob/61503d78fc106fed437c6450de2558469946a2fc/Navigation/Sidebar/SidebarBottomBar.swift) keeps a centered Space strip between separate Library and Create actions, with an independent download indicator and hover hint. [Chromium `VerticalTabStripRegionView`](https://chromium.googlesource.com/chromium/src/+/8aa94ad7b97c39358dd44965188644bd1809db0c/chrome/browser/ui/views/frame/vertical_tab_strip_region_view.cc) owns a bottom new-tab command, not the three-part Library/Spaces/Create dock. Use the supplied Arc crop over either reference’s artwork. No screenshot trace or copied icon is bundled: AGC draws its own fixed tray with confetti and transparent slot, a ringed planet, and rounded plus strokes. The static vector paths are kept and painted through the existing native renderer; no per-frame parser or browser callback. Keep the hover hint, download ring, Create menu, 30 pt desktop actions and shared safe-area/overflow layout. Touch targets and default touch artwork are preserved.

In the 2× reference crop, thresholded ink measured about 12.5×15.5 pt (Library), 13.5×9.5 pt (Saturn), 7–7.5 pt (dots) and 13×13 pt (plus). The previous signed AGC view showed an outline tray, a vivid accent Space symbol and smaller muted dots. On the new 2× signed window the measurements are about 12.5×16, 13.5×10, 7.5×7.5 and 13×13 pt, respectively; the five centers have a 26.5 pt pitch. On the dark reference, primary opacity estimated from the supplied composite is roughly 0.56 for Library, 0.50 for the selected Space, 0.18 for inactive dots and 0.60 for plus. Keep adaptive primary ink, the existing small selection/press feedback, and the established 23 pt edge/24 pt base action centers. The Arc build, exact compositing, light appearance and confetti hover animation are not matched by this static comparison.

Saturn is opt-in under Space Icon, not a migration of the current Space. Store the extra variant additively while writing a supported native star in `icon`; older builds can still read the record and render the star. Existing native icons and unconfigured dots are unchanged in the database. The focused test verifies schema upgrade, placement and actual menu actions; both signed Spaces phases retained context isolation and clean shutdown.

### AGC-477 — Keep Favorite tiles free of a reset arrow

[Nook `PinnedGrid.swift` at 61503d7](https://github.com/nook-browser/Nook/blob/61503d78fc106fed437c6450de2558469946a2fc/Nook/Components/Sidebar/PinnedButtons/PinnedGrid.swift) gives its tile the `hasLeftHome` and `resetToHome` affordances; AGC previously exposed them as an extra hover button in both tile layouts. Chromium's [bookmark bar](https://chromium.googlesource.com/chromium/src/+/main/chrome/browser/ui/views/bookmarks/bookmark_bar_view.cc) opens bookmarks rather than holding live Favorite pages. Keep the Arc-facing tile clean per the developer’s comparison: move reset into the existing Favorite context submenu **Edit Pinned Page**, only when away. It uses the same page and saved URL, not a replacement of the saved URL. Single-click, local scroll hover, badges, dragging and pinned rows are unchanged. The menu placement is AGC's way to preserve access, not a claim about Arc's exact submenu or double-click behavior.

Move the shared Favorite grid into its own bound rendering module. An initial inline change hit two `zend_objects_store_del` crashes on the signed fixture’s first draw with the tracing JIT; after extraction the fixture painted normally with tracing still enabled. This records the reproductions and retest, not a diagnosed Zend defect. A 2× signed hover capture of a Favorite away from home and small/overflow headless checks verify the arrow is absent.

Use [ROADMAP.md](../ROADMAP.md) to track next work and acceptance results;
this document records the reasons for architecture choices and solved lessons.
