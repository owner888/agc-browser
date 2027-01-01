# AGC Browser

A developing Chromium-based desktop browser with a native PHP user interface, built on [MyPHP](https://github.com/owner888/myphp). The initial browser chrome follows a sidebar-first design, with Chromium web content rather than an HTML application shell.

**Status:** M0 and M1.1–M1.8 passed measured macOS arm64 tests, including normal CLI packaged HTTPS and shutdown. The first AGC Browser M1 integration prototype builds and passes model/headless UI tests; interactive real Google page, multi-tab clean quit, continuous zoom, progressive loading/Stop verified on macOS; foreground LaunchServices recurred once, lazy New Tab correction confirmed working by the developer; repeated launch checks pending; broader permission/profile and UI regressions remain pending. This is not a production browser release.

## Architecture

| Layer | Technology |
|---|---|
| Application | PHP 8.4+ / 8.5 |
| Native UI | MyPHP, SwiftUI-style views |
| State | Automatic Observation |
| Persistence (planned) | MyPHP Data / SQLite |
| Desktop web engine | CEF / Chromium preview |
| Desktop graphics | Metal / Direct3D 11 / OpenGL |

This repository owns the browser product. The reusable Chromium integration, platform hosts, runtime packaging and native integration tests belong to MyPHP. See the [product roadmap](ROADMAP.md) and [framework integration roadmap](https://github.com/owner888/myphp/blob/main/docs/browser-roadmap.md).

macOS Apple Silicon is the first desktop target, followed by Windows and Linux. iPadOS is a separate target with MyPHP's system WKWebView, not a Chromium fallback on desktop. Existing MyPHP applications will not need to bundle Chromium.

### iPadOS development preview

If XCUITest hangs at teardown, run `sh scripts/check-ipad-runner.sh "$UDID"` first on a booted iPad simulator. It runs one XCTest control with a 60-second test allowance, without launching the browser. The printed evidence directory contains `runner.log`, `runner.xcresult` and, when the result bundle is readable, `summary.json` even after a test failure. A timeout or an empty retry suite is not a pass. Keep product UI acceptance separate.

The first-run engine picker wraps the same five choices as the window narrows. For `testSharedWelcome`, use a fresh disposable profile and `AGC_TEST_WINDOW_RESIZE=1` to exercise selection across resize, Back and relaunch.

Use MyPHP `ac5ffbb0` on the local `integration/agc-adaptive-416` branch. It retains the AGC-448 page teardown and final keyboard refresh from `7e191641`, plus the adaptive and iOS extensions (`IOS-WK-82` scene routing and `IOS-ICON-01` asset catalogs). It includes `1556278f` (split query and codecs-8 PiP) and `faa5f5e9` (CEF-56 macOS image copying). Stock 2.3.9 lacks required APIs such as `Env::navigationSplitViewCollapsed()`; the upstream split query alone does not supply the other adaptive APIs. Use that CLI and its matching launcher together, not a mix of installed PHP bindings and a different launcher. `testIndirectInput` needs a fresh workspace, a visible software keyboard and access to example.com and example.org. It checks that the hovered New Tab action keeps its localized accessible name, then checks 15 committed rows before scrolling.

**One app identity:** macOS and iPadOS use **AGC Browser** (`com.agc.browser`). The root `myphp.json` supplies both targets. `scripts/stage-ipad.sh` requires host PHP GD and a MyPHP checkout with IOS-ICON-01; it derives the opaque iPad AppIcon from the shared Multicolor artwork, without the desktop shadow. New macOS preferences also default to Multicolor; any saved icon choice is preserved. Use `testAppIdentity` on a disposable simulator to check Home Screen launch. The former preview installation and its data are separate; this does not move profiles or delete files.

**TestFlight checklist:** use the same product identity, not a second preview ID.

The developer identifier and the [iOS app record](https://developer.apple.com/help/app-store-connect/create-an-app-record/add-a-new-app/) are separate. Use MyPHP IOS-TF-02 or later for automatic distribution signing at export. Run `php scripts/check-ipad-location.php` on the extracted signed `.app` as well as the staged project.

With MyPHP IOS-TF-01 or later, run this local inspection from the repository root on a Mac with Xcode:

```sh
project=$(sh scripts/stage-ipad.sh)
MYPHP_NO_XCODE_PROVISION=1 myphp testflight -build 1 "$project"
ls "$project/dist/testflight/"
```

This produces an **unsigned** iPad device archive, not an installable IPA. Build 1 is an example, not a reservation in App Store Connect. Never distribute a simulator build or an ad hoc copy. See [MyPHP mobile packaging](https://github.com/owner888/myphp/blob/main/docs/mobile.md) for separate online modes. Automatic provisioning can modify Apple signing assets; validation transmits the package to Apple. Both require authorization.

1. Confirm the Apple team, explicit bundle ID and matching iOS app record in App Store Connect. Check the release version and choose an unused build number.
2. Build for `iphoneos`, not `iphonesimulator`. Verify the distribution signing path, provisioning profile, entitlements, privacy declarations and packaged icon. A simulator signature or an `.ipa` filename is not enough.
3. Validate the distribution build. Upload only when authorized. Verify processing and availability to the intended internal testers separately from App Store review.

General uses MyPHP `eb35ceb9` to choose between an available utility window and a sheet at presentation time. It keeps one form with capability-specific sections in the desktop window and tablet sheet. Open **More → Settings** in the primary iPad workspace for language, tab restore, inactive tab unloading, search engine, Space appearance and website retention. These use the shared General form and existing WebKit consent flow. Desktop-only settings are not offered.

On an empty launch **New Tab** opens the same command palette as macOS. Dismiss it without creating a page, or submit a destination. The sidebar, Actions and ⌘T use the same draft. Restored iPad scenes keep their selection.

**Compatibility target: iPadOS 26.0 and later, iPad only.** Website JavaScript is enabled on both 26 and 27+ with the IOS-WK-93 launcher. On 26 this app explicitly uses WebKit/system location handling (`MyPHPWebKitSystemLocationOnIOS26`); the app does not declare location access or accept an existing grant. This is not the per-site denial available on 27+. A site waiting for a position may stall. If the start page says JavaScript is off, check that the app was repackaged with the matching launcher and opt-in. Static-mode site data is not exposed to the new scripted view; a fresh login may be needed. Simulator results are not device qualification.

Both entries use [view.php](view.php), [one adaptive root](src/Views/BrowserWorkspaceView.php), [BrowserState](src/BrowserState.php) and the full [BrowserWorkspace](src/Views/BrowserWorkspace.php). The same plain sidebar shows the Space background when collapsed into a stack. The iPad entry keeps its own spaces and preferences in app storage. Tab restoration is off by default. Submit a public HTTPS hostname or search terms in the shared address panel. The field requests the web-search keyboard with **Go**, no automatic capitalization and no autocorrection. For a verified search without website JavaScript, use `!ddg IANA example domains`. This requests DuckDuckGo HTML explicitly; no automatic change to the default provider. Only DNS-style HTTPS URLs on the default port are admitted. Same-origin links stay in WebKit. For an eligible cross-site link, tap the link icon in the toolbar and check the destination. Choose **Open**, **Open in New Tab**, **Open in Background**, **Edit**, **Copy Link** or **Dismiss**. A new-window link opens only in an independent tab. Longer hosts require full address review with Edit. The address lock requires WebKit server trust and secure content after a document finishes; pending addresses use a globe. Back and Forward use the original WebKit view, not a reconstructed history list. By default, tabs in the same profile share temporary website data until the last tab in that profile closes. Each tab has its own icon. WebKit reads the first declared same-origin PNG/ICO or inline PNG; other sites keep the default icon. URL rules do not check resolved IPs. The default offline test factory still blocks all network URLs. There is no desktop profile import or sync.

The Library fits the available window width, with a scrollable category rail when vertically constrained. Back stays pinned.\n\n**Library → History** keeps the last 200 distinct regular addresses per
profile in memory until process exit by default. These include queries and fragments.
Search, tap to revisit, choose the row’s Actions menu to remove it, or confirm **Clear History**.
Private visits are excluded. Clearing the list leaves open tabs, saved
items, tab restoration, cookies and each page's Back list alone.

Choose **More → Restore tabs on startup** to save regular tab titles and committed HTTPS addresses (including queries and fragments) when the app becomes inactive or closes normally. The selected tab or split pair reloads on startup; other tabs wait for selection. Turning it off removes the saved tab and window records. This setting alone does not restore cookies, page history or form state.

**More → Keep website data** is separate and off by default. Confirming closes regular tabs and starts a fresh profile store. WebKit can then keep persistent cookies and website data across launches. Private tabs remain temporary. Controlled form tests cover same-origin login and logout, not third-party accounts. When WebKit asks to resubmit a POST, only an explicit Send in the foreground confirmation may repeat it. A site can still require sign-in, including when moving from scriptless to scripted browsing. Turning this off asks before clearing all regular website data.

Open **More → Website Data** to search the current regular profile’s WebKit groups. A Cookies label indicates cookie storage, not its contents. Removing one confirmed group can affect related subdomains but keeps other groups and the retention setting. Live pages can write data again. This applies to the current script partition only.

Choose **More → Clear Site Data…** and confirm to close all regular tabs across spaces and remove their cookies and website storage. A new local tab opens. This also turns off **Keep website data**. Saved items and other preferences are kept. If clearing was interrupted it resumes before opening websites.

Choose **More → Private Browsing** to open a separate temporary workspace. The regular tabs stay open but do not share website data with it. Use **Close Private Tabs** in the sidebar or close the last private tab to return. In a compact window use Back to reveal the sidebar. Private Browsing does not make you anonymous to websites or networks.

On an eligible iPadOS 27+ secure page, **More → Site Permissions…** offers separate **Block** (default) and **Ask** choices for camera and microphone. Ask lets the site request access through WebKit and the system, not an automatic grant. Retry the website action after changing a choice. Leaving the document or entering the background resets it. The sheet closes when the app loses focus; reopen it to read the current policy. Camera and microphone stay blocked in private browsing and on 26. Location reads **System** on 26 and **Block** on 27+. The 27.2 simulator showed the real WebKit site prompts on `webrtc.github.io` and the tests denied both. App-level OS consent and capture have not been verified.

Regular secure pages can request the system Files picker for a main-frame file input. Private tabs do not allow file selection. The picker imports temporary copies; only select files you intend to share with the website. The simulator fixture verified ordinary same-origin multipart POSTs with single and multiple files. This is not a camera capture control. Local Files selection was verified in the installed simulator previews, not on a physical device.

For a same-origin HTTPS link marked for download, choose **Save Download** in a regular tab. Only after that action can WebKit stage a file for export to Files. The active tab shows download progress and a cancel button. After all bytes arrive, confirm the destination in Files; a full bar alone does not create a history entry. The preview accepts unencoded PDF, PNG, JPEG, plain text, ZIP and generic binary downloads of known size up to 256 MiB across active transfers, including paused files. Temporary copies may require additional storage. Pause and resume in the same tab when the server supports byte ranges and supplies a strong ETag. For an approved response over 32 MiB, the iPad target requests continued execution with system progress. Without a grant only brief UIKit time may be available. Both installed simulators reported scheduler unavailable (1); a short UIKit task bridged Home and return. Sustained admission and duration still need a device. Files waits for the same active scene. Denial or expiry cancels the unfinished download. With Keep website data enabled, pause and choose Resume later to replace the profile’s previous checkpoint. Save the same link again within 24 hours to resume, even after relaunch. The OS can evict it sooner; Clear Site Data removes it. A fresh download may follow up to three same-origin HTTPS GET redirects. Redirected files cannot pause or resume. No cross-origin download redirects, private downloads, automatic attachments or persistent background transfers.

**Library → Downloads** keeps the last 200 successful regular exports independently of tab and website storage. Search by source host or generated name. The receipt shows the staging name and size, not the name or location you chose in Files. Removing a receipt or clearing download history does not delete the exported copy.

Use the matching MyPHP source checkout with UI-SPLIT-04, UI-POPOVER-01 and IOS-WK-01 through IOS-WK-56 (after v1.218.2). On a regular iPad the navigation buttons live above the sidebar address, not across the page. A hidden sidebar or compact stack keeps navigation in the detail. The shared toolbar uses native WebKit controls and isolated page events, including reload of the bundled document. These launcher exports require a fresh build for device testing, not a PHP-only hot reload. Run the workspace tests without building an app:

```sh
php ../myphp/bin/myphp test tests/ipad_preview_test.php
```

For an offscreen iPadOS check without building or installing the application, use an already booted iPad Simulator, Xcode and iPadOS 27+, a local MyPHP source checkout with the IOS-WK-56 test host, matching dual-stack simulator PHP runtime and cached SQLite source:

```sh
../myphp/scripts/check-ios-webkit.sh <iPad-simulator-ID> tests/ipad_webkit_smoke.php
```

For an already booted **26.x runtime**, use the local-only baseline with Xcode 27:

```sh
../myphp/scripts/check-ios-webkit.sh <iPad-simulator-ID> --ios26 tests/ipad_webkit_smoke.php
```

A separate WKWebView probe uses an ephemeral loopback server to distinguish identical requests and inspect redirects. It does not use the browser to open URLs.

The baseline also seeds two synthetic history entries to check that a page cannot switch origins through script history. This is not a real network request.

The iPadOS 26.0 simulator passed this local baseline with IOS-WK-26. It checks that a same-document address change preserves both `#` and escaped `%23` and that reloading restores the built-in page. This does not enable external sites.

On 27.x the baseline refuses to run unless prefixed with `MYPHP_TEST_WEBKIT_SDK=260000`. That simulation checks the local workspace and HTTPS refusal, not 26.x WebKit, permissions or successful browsing.

For the same offline test with reduced SDK capabilities, prefix the command with `MYPHP_TEST_WEBKIT_SDK=180300`, `180400` or `260000`. This changes the test build, not the simulator OS. Those fixtures use the offline factory and explicitly test rejection of scripted URL loads.

The smoke test uses PHP streams to bind both loopback families. An older simulator runtime may advertise IPv6 but fail to bind `[::1]`. Use a rebuilt Embed library, not a PHP hot reload. The browser does not gain a network exception.

This runs native delegate, two-port HTTP redirect and attachment response, loopback TLS rejection and embedded PHP tests, including Stop during reload, replacement of in-flight requests, same-URL retries and same- and cross-origin history restoration with immediate departure after scrolling, resized article views, native page zoom, manual opt-out, script denials and app vetoes. It also runs the shared browser zoom commands and compares the tab and page factors with the actual CSS viewport width. The same fixture checks Find in page, including switching tabs, reloading and closing. The touch toolbar opens the shared search bar. The checks do not start the browser UI or qualify external navigation. A separate simulator-only permission probe attaches a temporary UIKit window and supplies camera and microphone usage strings to its own executable. No OS grants or browser permission changes are required. On 27.2, the Notification API was unavailable, not denied by a tested policy.

The local preview compiles native WebKit rules for HTTP(S) and WebSocket URLs before creating a page. Compilation failure leaves native tabs unavailable rather than starting unfiltered. This is a second layer alongside the restrictive Content Security Policy (CSP). The Embed fixture checks that image, script, frame, Fetch, XHR and WebSocket attempts are blocked on initial load and after recovery. A separate two-port control confirms that navigation policy alone does not prevent cross-origin network requests.

For the per-site test run `tests/ipad_webkit_records.php` in the same online Embed host. It visits example.com and sets an isolated example.org control cookie without a second site request.

For the explicit storage test use the same simulator, a fresh `SIMCTL_CHILD_AGC_TEST_STORAGE` (32 lowercase random hex digits) and `SIMCTL_CHILD_AGC_TEST_IPAD_HTTPS=1`. Run the Embed check with `tests/ipad_webkit_storage.php` four times, setting `SIMCTL_CHILD_MYPHP_TEST_STORE_PHASE` to `seed`, `restart`, `empty`, then `recover`. This uses a disposable catalog and example.com. The synthetic cookie is restricted to a path the test never requests.

If a WebKit content process ends, only its tab shows **Try Again**. For websites this revalidates the last committed HTTPS URL and sends a fresh GET, not a form replay. Offline tests recover the bundled document. It does not restore unsaved changes. The default offscreen fixture simulates the delegate notification and never terminates processes.

The network checks require IPv4 and IPv6 loopback and a local `localhost` name. They do not access a LAN service. WebKit does not need the system local network grant ([Apple TN3179](https://developer.apple.com/documentation/technotes/tn3179-understanding-local-network-privacy)); the preview relies on explicit restrictions, not that prompt.

A failed first load uses the shared tab or split-pane error view. Try Again reloads only that tab's bundled document. A failed request over a usable page leaves it mounted and shows a brief notice only in the selected tab. No failed URL or raw system message is displayed or used for retry.

The installed `testSplitPanes` test uses two live pages, a 100pt divider drag, rotation and a pane close (MyPHP UI-DRAG-01). The split fixture starts two local pages together, checks that both retain their open disclosure and adjust their CSS widths, then exercises a refusal, simulated process loss, swap during recovery and close during reload. The companion headless test uses the same workspace at 320–1376 points wide, including both divider limits. The host also calls the UIKit gesture delegate filter to check page selection and cancellation. Neither test synthesizes a physical tap or rotates a packaged app.

The loopback storage probe checks same-URL isolation, reload and reopening after close. The browser fixture separately checks that the PHP page and view are collectible and the host releases all six isolated views, delegates and stores. Cache Storage entries were not reliable across reloads on the simulator. The preview does not share website sessions across tabs.

For an **optional online** framework test, run `../myphp/scripts/check-ios-webkit.sh <iPad-simulator-ID> --example-https`. It loads `https://example.com/` in a separate, isolated simulator view with WebKit certificate validation and tests Fetch before, during and after blocking that exact URL. For the **browser** integration test run `SIMCTL_CHILD_AGC_TEST_IPAD_HTTPS=1 ../myphp/scripts/check-ios-webkit.sh <iPad-simulator-ID> tests/ipad_webkit_browsing.php` (on 26, insert `--ios26` before the file and set `MYPHP_TEST_WEBKIT_SYSTEM_LOCATION=1` to match the app; omit the variable for the scriptless control). It opens example.com only; keyword submission is tested with a local blocking rule, not against the provider. To also submit the fixed sample query to DuckDuckGo HTML and check for an IANA result link, set `SIMCTL_CHILD_AGC_TEST_IPAD_SEARCH=1` in addition.

Script-enabled iPad pages allow `wss://` with the same URL host and port restrictions as HTTPS. Plain WS, scriptless and offline sockets remain blocked. Add `SIMCTL_CHILD_AGC_TEST_IPAD_WSS=1` to the online browsing fixture to send a fixed message to `wss://echo.websocket.org/` and check a loopback refusal.

The online iPad preview accepts public HTTPS GET embeds but not cross-origin form submissions to frames or frame-initiated top-level navigation. Add `SIMCTL_CHILD_AGC_TEST_IPAD_FRAME=1` to check a public Selenium iframe from example.com in the browsing fixture.

Use `tests/ipad_webkit_restore.php` instead of the browsing fixture with the same HTTPS opt-in to check regular session recovery in a disposable database. It only loads example.com.

For an installed simulator run (verified on 26.0 and 27.2), boot an iPad Simulator in Xcode and run from the repository root:

```sh
project=$(sh scripts/stage-ipad.sh)
php ../myphp/bin/myphp run -d <iPad-simulator-ID> "$project"
```

For the daily browsing Release regression (AGC-467), install the ordinary signed, non-diagnostic simulator build on a **disposable iPad simulator with fresh app data**. Run one case per fresh installation:

```sh
sh scripts/check-ipad-daily.sh "$UDID" search
sh scripts/check-ipad-daily.sh "$UDID" navigation
```

The first case submits `!ddg IANA example domains` through the software Go key, opens a real IANA result (approving the existing link review if shown), and verifies Back and Forward on both origins. It requires working public search, not a provider or challenge page. The second uses Example Domain, the Selenium JavaScript fixture and IANA to prove that Reload resets a changed document, Home and activation keep the live edit, and terminating/reopening with opt-in restoration restores the selected and second tab, not the transient edit. The runner preserves logs and `.xcresult`, bounds execution and requires one confirmed pass rather than a successful empty retry suite. Simulator 26.0 passed both cases. On 27.2 all product checkpoints were seen, but XCTest waits for pending crash logs during teardown, including in an independent control that never opens AGC Browser; do not count those runs as passes. This is not physical device coverage.

For the installed workspace test, use a dedicated, already booted iPad
simulator with fresh preview data, English or Simplified Chinese UI,
the software keyboard enabled and network access to `example.com`,
`www.iana.org`, `httpbingo.org` and `webrtc.github.io` (27+). The two
WebRTC tests check site prompts and only select Don’t Allow. **Use only disposable preview data**:
`testWebsiteData` sets a synthetic cookie, removes that site group and
confirms Clear Site Data, closing all regular tabs. Do not run two
test sessions against the same simulator at once.
This test opens a real HTTPS page, rotates the simulated device and
changes tabs. `testWorkspaceRelaunch` toggles tab restoration, backgrounds and
terminates the preview twice and verifies opt-in and opt-out after launch.
It also exercises Actions and More, dismissing the menu over a real
link, and entering and closing private tabs. It installs only the test
runner, not the browser. Use a fresh test directory for each run.
Opt-in launch checks: add `GCC_PREPROCESSOR_DEFINITIONS=AGC_TEST_LAUNCH=5` and select **one method per invocation** using `-only-testing:WorkspaceUITests/WorkspaceUITests/<method>`. Use a disposable empty regular workspace with startup restore off. `testEmptyLaunch` measures process launch through first responsive frame and separately logs Return to the first observable HTTPS body. `testPrepareLaunch` creates 48 real tabs, enables restore and verifies them after relaunch. Run `testRestoredLaunch` to measure with that fixture, then `testFinishLaunch` to turn restore off and verify the empty workspace. Do not run the setup or cleanup against personal data. These are not boot-cold or network-only timings.

Use `AGC_BENCH_TAB_HEAP=1 myphp test` for 26 synthetic PHP rounds (paint, overview, 11 Close clicks). `pendingContexts` counts discarded passes still alive before test-only GC. `live` and `reserved` are PHP bytes after GC and releasing the probes, **not** physical footprint. No page engine is started by this test.

For single-action controls, compile with `GCC_PREPROCESSOR_DEFINITIONS=AGC_TEST_TAB_ACTIONS=6` and select `testTabAddCloseMemory`, `testTabSwitchMemory`, `testTabBackgroundMemory`, `testTabOverviewMemory`, `testTabEmptyDraftMemory`, `testTabTypedDraftMemory`. The two draft controls cancel without navigating; one types the same URL as AddClose without Return. Use an empty disposable regular workspace with restoration off. Each method launches fresh, prepares two HTTPS tabs and verifies it is back on the second after every operation. Compare `physical_absolute` within each series only.

For a separate simulator soak run `python3 scripts/soak-ipad.py /path/to/myphp <UDID> /tmp/new-series.jsonl --rounds 50`. Use a **disposable, booted iPad simulator** with the regular signed simulator build installed and the matching MyPHP checkout and simulator runtime (`MYPHP_PHONE_BUILD`). The runner temporarily replaces that installation, uses a fresh workspace and restores the original binary on exit. The default `address` mode opens the actual draft, sets its value and submits via product commands; `--mode direct` omits the draft. `--mode input` instead exercises marked text and commit on the native workspace responder, verifies the resulting address and samples the MyPHP 7e191641 text caches. This tests the input protocol, not a keyboard provider. Each run adds one warm-up round (0). `physical` is the browser task footprint; `mallocUsed`, `mallocCapacity` and `mallocBlocks` are allocator statistics. `defaultUsed` and `defaultBlocks` sample the default malloc zone and overlap the totals. Do not compare block counts across allocator configurations as object counts. `dirty` is a separate host `footprint` snapshot at each return. All sizes are bytes; a missing VM category is not a live allocation count. Only accept exit 0 with the final `done` record. `--mode idle`, `--mode render` (330 alternating sidebar titles per round) and `--mode draft` (11 cancelled marked drafts) retain only the original page. `--background` switches to Settings and back at the full checkpoint each round; `--recovery` adds checks at one and five minutes idle followed by a final switch. The same PID and actual scene callbacks are required. This does not synthesize key presses, drive Home or count WebContent memory.

Use `--mode input --background --recovery --rounds 50` with the simulator driver for the full series. After a successful exit, run `python3 scripts/report-ipad-soak.py /tmp/new-series.jsonl`. For a separate direct control replace `--mode input` with `--mode direct` and add `--direct` to the report command. The report requires zero keyboard show notifications for this mode. Counts are notifications, not numbers of keyboards. AGC-454 (+34.93/−0.41 MB on 26.0/27.2) did not measure keyboard presentation. AGC-459 with software keyboard frames recorded showed growth on **both** simulators (+50.07/+44.92 MB); direct controls +8.41/+8.54 MB. Different timings, models and runtimes; neither qualifies hardware or closes the independent XCTest gate.

`--uikit --mode draft` repeats marked input in a plain `UITextField` over a single WKWebView. Compare `--uikit --mode held` (eleven edits in one focus session per round) and `--uikit --mode reload` (eleven focus sessions with a deliberate `reloadInputViews` before each dismissal). These controls do not navigate; `--uikit --mode direct` instead opens and releases real documents without focusing the field. The driver records edits, focus sessions, explicit reloads and keyboard notifications separately. The simulator-only control reuses the staged manifest and icon, not the executable. It links no PHP app or MyPHP engine. Use a new output for each control; never pool native and product traces. Run simulator builds sequentially or use distinct `MYPHP_PHONE_BUILD` caches for concurrent builds. No browser security behavior is validated by this fixed-host control.

For the automated **physical iPad** input-memory comparison, use the browser's matched MyPHP source and stage a dedicated diagnostic build:

```sh
project=$(python3 scripts/ipad-input-memory.py stage)
MYPHP_NO_XCODE_PROVISION=1 /path/to/myphp/bin/myphp build -platform ios/arm64 "$project"
php scripts/check-ipad-location.php "$project/dist/agc-browser.app"
```

Use an existing Apple Development profile for `com.agc.browser` that includes the paired iPad. Verify the signed device bundle and `get-task-allow`; installing replaces the same bundle, so only install on an approved test iPad without uninstalling or clearing data. Run from the Air with the device unlocked, the app in one full-screen scene, and a docked software keyboard available (no external keyboard that hides it):

```sh
python3 scripts/ipad-input-memory.py record "$DEVICE" "$NEW_EVIDENCE_DIR"
```

The default is 30 identical synthetic edits per arm in fresh processes, with a 5 s slot per edit. The host launches without a console attachment and copies completed evidence only after the matching arm has sampled all checkpoints; it fails on a timeout or missing data. It drives the product address commands and the native text responder, verifies software-keyboard presentation and dismissal, and returns `held.jsonl`, `churn.jsonl`, and `summary.md`. `--trace` optionally records Allocations in each arm; `--rounds 3` is a setup smoke, not the 30-edit gate. The fixture stores test data under separate temporary roots. It never submits the draft, and only opens the fixed `example.com` page. Compare the matched keyboard-closed baseline, final return and 30/60 s idle points; intermediate held/churn observations differ in keyboard visibility. The probe measures the app task only, not WebContent or tactile input. Do not ship this staged diagnostic package; use the normal iPad staging command for ordinary builds.

For the unattended **physical iPad tab-memory regression** (AGC-464), stage independently from the address-input control:

```sh
project=$(python3 scripts/ipad-tab-memory.py stage)
MYPHP_NO_XCODE_PROVISION=1 /path/to/myphp/bin/myphp build -platform ios/arm64 "$project"
php scripts/check-ipad-location.php "$project/dist/agc-browser.app"
```

Install only the verified development build on the approved test iPad using the existing signing profile and the same app ID; do not uninstall an existing app or clear its data. Keep only one visible AGC Browser scene. After pairing and unlocking, use a new output directory for each command:

```sh
python3 scripts/ipad-tab-memory.py record "$DEVICE" "$SMOKE_EVIDENCE" --smoke
python3 scripts/ipad-tab-memory.py record "$DEVICE" "$FULL_EVIDENCE"
```

The three-round smoke verifies transfer and actual background/return before the 25-round run. The app waits for the entire `resume` line and keeps each run-scoped acknowledgement immutable until the sender has finished; do not clean up live handshake files. Each full round lasts at least 60 seconds, grows from one to twelve fixed HTTPS tabs without the keyboard, opens system Settings without changing settings, reactivates the **same** app process, closes eleven tabs and verifies that the original document and view survived. After the final one-tab checkpoint the host acknowledges and leaves the device alone for idle samples at 1 and 5 minutes. Both `events.jsonl` and `summary.md` are required. If CoreDevice cannot activate Settings or transfer the handshake, fail the smoke rather than silently omitting background trips. The driver does not monitor independent WebContent processes, represent human touch, or decide whether memory is stable. `--simulator` uses the same handshake on an already installed disposable simulator build; it does not count as paired-device evidence.

For a bounded memory test add `GCC_PREPROCESSOR_DEFINITIONS=AGC_TEST_TAB_CYCLES=10`
and select `testTabCycles`. Each pass grows an example.com tab to
12 committed HTTPS tabs on alternating example.org and example.com hosts, backgrounds and reactivates, then closes
the eleven new tabs. Use a separate run for the native lifetime test:
set `SIMCTL_CHILD_AGC_TEST_IPAD_TAB_CYCLES=1` for the `ipad_webkit_smoke.php`
Embed command. Expect 24 distinct isolated views released. This requires
a matching MyPHP test host (IOS-WK-57) and real SDK capabilities, but
does not request external URLs. Omit that variable for standard smoke.
For the longer repeat use `AGC_TEST_TAB_CYCLES=25`. With the isolated result run `php scripts/report-ipad-memory.php <result.xcresult> 25` for a Markdown table. Check 26 complete
cycles including warm-up and 25 physical memory samples; compare the
first/last values, medians of five and last ten range. Export the raw samples with `xcrun xcresulttool get test-results metrics --path <result.xcresult>` and use `physical_absolute` for the end values. A passing UI cycle is not a memory stability verdict. On 26.0, first-to-last growth was 190,825 kB (AGC-432), 43,566 kB on `9328a8ef` (AGC-441), then 48,333 kB on `7964d8ea` (AGC-443). The last run ended at 189,256 kB versus 192,828 kB before integration, but started lower too. The repeat on `e3207ccc` (AGC-447) ended at 181,375 kB with 42,714 kB growth. That launcher was superseded: **the 25-round gate on `7e191641` remains open** after XCTest idle waits and minimized-keyboard failures (AGC-449). No sustained plateau yet. This measures the
app process, not WebContent or total device pressure. Repackage with MyPHP `9328a8ef` (includes `20f4f63e`) or a build containing both fixes for immediate release of discarded memo passes and hidden list owners. The headless touch-close check uses weak references and does not force collection after the tap.

`testWindowResize` is opt-in: add `GCC_PREPROCESSOR_DEFINITIONS=AGC_TEST_WINDOW_RESIZE=1`
to xcodebuild on a dedicated 13-inch iPad in Windowed Apps mode, starting
full-screen in portrait with the lower-right resize handle. It shrinks the
window, uses compact Back, reselects the page and expands the window.
`testEditPinnedAddress` checks invalid URL rejection without saving.
`testSavedSites` requires a disposable empty catalog with session
restore off. It adds and renames a favorite, cancels a further change,
pins a tab and checks persistence and removal across restarts.
Command-W cancels an unsubmitted New Tab draft without closing the current website. `testCommandKeys` checks the surviving website and sends a plain key, then Command-L/T/W/F/R using
XCTest key events. The first command immediately after cold launch
is not reliable in the 26 simulator. No physical keyboard was attached.
`testAddressEditing` replaces the simulator clipboard with example.com;
use an isolated clipboard. `testPinyinAddress` needs Simplified Chinese
Pinyin already active and skips without the Chinese keyboard key.
`testPageGestures` holds an IANA link, uses the WebKit Copy command,
follows the link, traverses history by toolbar and pinches to enlarge text.
`testFindInPage` searches the IANA page for domain and checks
first → second → first, then closes the bar and keyboard.
Use **Actions → New Space**, then **Space Actions → Move to** beside
the space name. Choose the space whose position you want. The bottom
dots follow the new order; each space retains its own tabs.
`testSpaces` creates and deletes Work284 in a clean Personal catalog.
`testPublicDocuments` also needs docs.python.org, www.php.net,
developer.mozilla.org and github.com. On a fresh simulator with no
saved form data, `testPublicForm` sends `agc286` and fixture defaults
to Selenium’s dedicated GET test page. No credentials or file selected.
Declare product layout once. MyPHP owns adaptive control geometry and presentation; avoid compensating for host padding or inferring layout from the input device. The visual baseline is the Arc-calibrated macOS workspace. **+ (Actions)** contains only New Space, New Folder, New Easel, New Boost, New Split and New Tab in desktop order. On iPad use **More** (the circled ellipsis beside the address) for private tabs, settings, windows and website commands. With `AGC_TEST_SCENES=1`, `testMatchedWorkspace` captures the floating window’s empty, create and draft states. Compare its logged point size with the same native macOS content size and scale. A macOS popover needs its own window capture. On iPad the Library, Space switcher and Create popover belong to the sidebar, not the webpage. `testWorkspace` checks the dock against the actual WebView in both orientations.
`testWorkspace` verifies regular dock targets (44 pt on iPad around the same 30 pt faces) and centered Space indicators. The Space strip is one sidebar inset: its slots follow the window control metrics. `testSpaces` and `testSpaceOverflow` exercise it directly.
The Space gradient extends behind the iPad system controls, while the sidebar and web page remain inside the safe area. The sidebar address keeps a 44 pt touch area. `testWorkspace` verifies portrait and landscape geometry; run in light and dark appearances.
`testActionsDismissAndPrivateTabs` checks the 40 pt Create rows across a 1 pt separator with 6 pt gaps on both sides.
For `testNewTabAppearance`, set `GCC_PREPROCESSOR_DEFINITIONS=AGC_TEST_NEW_TAB_APPEARANCE=1` in light appearance or `=2` in dark. This samples the native start surface below the search control, not a remote site.
New iPad tabs show one centered native command entry on the Space background, with storage and script status. Tap to open the existing palette for this tab. The isolated local initial document is not browser chrome.
The regular sidebar keeps the same dashed Favorites target before the first page. Drag a loaded tab by its grip to the target, or tap the target to save the current page. Private tabs have no Favorites target. Long press still opens saved item actions. Choose **Add Tab to Folder** on a folder to start a draft; submit an eligible HTTPS destination to pin and open it there.
`testWindowResize` verifies the compact More menu, in-page Find, the 44 pt stack Back button, re-selection and expansion. Regular layouts retain direct Close and Find while Back, Forward and Reload stay anchored above the address. MyPHP sizes the sidebar symbols; the same split decision groups page commands under More in the compact stack.
Use MyPHP UI-SPLIT-05 or newer for the shared 36 pt sidebar rows and 16 pt icons. Tab and folder labels use the same 13 pt medium font as desktop, including selection. The address bar paints 36 pt within a 44 pt touch target; the dock preserves 44 pt touch areas around the desktop icon centers.
The same theme editor keeps Reset and Done outside the scrolling controls in short windows. `testSpaceAppearance` uses a temporary Space to check a preset, forced dark and light appearances, switching, sidebar collapse, reset and removal. iPad uses the active Space’s app appearance; UIKit and WebKit may follow the same traits. This does not change system settings or inject page styles.
`testSpaceOverflow` starts with Personal, creates five disposable Spaces, checks the last 44 pt button, scrolls both ways without paging the sidebar, taps both ends and removes the five. The iPad overflow strip requires MyPHP UI-SCROLL-01 (local source, not the stock 1.218.2 release).
Set `AGC_TEST_COLD_COMMAND=3` in the UI test target’s preprocessor definitions and run `testColdCommand` separately on a disposable simulator with the software keyboard enabled. It reports every first Command-L miss as a failure, even if tapping the native start action works. A previous 26.0 run lost the modifier. No product retry or focus override.
Sidebar rows and split halves use one drag binding. A held Favorite in a scrolling dock uses a local value rather than a URL. Resizing the Favorites grid during a direct tile drag cancels the reorder if the column count or spacing changes. Touch controls stay available while a pointer highlights a favorite. MyPHP UI-INPUT-02 keeps finger presses separate from hover. In regular-width touch sidebars drag over a tab title to scroll; a separate trailing grip is the drag source. With the window resize flag, `testTabScroll` creates twelve tabs and pans from a row and from a gap, then reselects the first document. Requires MyPHP UI-SCROLL-02.
`testTabReorder` swaps two ordinary rows in both directions without changing the selected website. `testPinReorder` moves two test pins, checks the order after relaunch and removes them. Use an empty simulator profile. The grip reorders within a section; edge auto-scroll and mixed folder heights are not verified.
`testFavoriteReorder` exchanges two 48 pt Favorite tiles, checks relaunch, cancels a drop over the page, checks again and removes both. It asserts positions by accessible name even when both icons are generic.
After relaunch tap a Favorite or a pin to open its saved HTTPS home. Selecting a live pin retains its current page. `testFavoriteReorder` checks the actual document after relaunch; `testPinReorder` navigates inside the pin, switches to another, returns and goes Back. This does not enable automatic browsing on startup or importing CEF history.
With the resize flag, `testGestureBoundary` pans an IANA page across the sidebar edge, then a tab row across the WebKit edge. Each gesture scrolls only its starting surface. It checks explicit Back and restores the window. Use a full-size windowed 13-inch simulator.
`testTabCycles` uses ordinary Close taps, checks the selected host after each close and verifies the overview count before and after backgrounding and after closing all eleven additions. Use the matching MyPHP launcher (UI-TAP-01) and PHP sources. The earlier 120 ms press was a diagnostic control, not the fix. Inspect per-sample physical memory, not just the mean peak.
On iPad, an explicit Favorite or Pin keeps its available WebKit icon with the saved URL. It survives relaunch without tab restoration or persistent website data. Editing the URL clears it. Sites without a supported icon keep the standard symbol. No external icon service or cross-tab cache.
Drag a tab grip to the top or bottom of the touch sidebar and hold to scroll. Release over the intended row in that section. `testTabEdge` checks a full twelve-row move, reverse scrolling and release over the header.
On touch, drag a pinned page by its grip to the center of a folder header to file it. Tap the title to expand or collapse. `testPinFolder` checks a fresh folder, child ownership across relaunch, HTTPS reopening, and cleanup.
With an empty test catalog, `GCC_PREPROCESSOR_DEFINITIONS=AGC_TEST_FAVORITE_GRID=1` enables `testFavoriteGrid`: save five public sites, move a tile across rows, relaunch and remove them. It depends on live titles; inspect and clean up the test sites if interrupted.
The Space strip settles on the display clock and respects Reduce Motion. For a deterministic headless timing sample use `AGC_BENCH_SPACE_MOTION=1 myphp test tests/ui_test.php`.

Both hosts virtualize Favorites beyond three rows. Use MyPHP `352047c6` (UI-SCROLL-04) for pointer insertion after scrolling. On touch, swipe to scroll. Pause briefly before dragging to reorder, or hold still for the menu. This requires MyPHP `77d92f1f` or later with local value drags. To run `testFavoriteOverflow`, stop a disposable preview with one space and no saved items, apply `tests/ipad-ui/favorite-overflow.sql` to its workspace store (expect 13 inserts), enable `AGC_TEST_FAVORITE_OVERFLOW=1`, and discard the fixture afterwards. Opening the last tile requires live IANA HTTPS.
Use MyPHP `37743757` for viewport-bounded lists. For the long-grid variant of the disposable fixture, set `.parameter set :total 81` in the SQLite CLI before reading the SQL (expect 81 inserts) and run `testFavoriteLongGrid` with `AGC_TEST_FAVORITE_LONG=1`. For the headless timing sample run `AGC_BENCH_FAVORITES=1 myphp test tests/ipad_preview_test.php`.
`testNestedFolders` uses a clean preview to rename a parent and its child with the soft keyboard, verify collapsed state after restart, and remove both.
Drag a folder’s trailing grip onto the center of another folder to move the whole branch. Drag a nested folder or pin to the upper edge of its parent to move it out. `testFolderMoves` uses an empty catalog and example.com.
Deleting a nonempty folder in the iPad preview asks before closing its pages. `testFolderDelete` verifies both cancellation and confirmation with a nested example.com pin. Repackage with MyPHP `a1d2e4a2` or a matching later launcher and PHP bridge.
For live iPad pages, swipe inward from the leading 20 pt of the page for Back, or from the trailing edge for Forward. Release past the threshold to commit; short swipes cancel. Zoomed content keeps horizontal panning. `testEdgeHistory` exercises live sites and reading position. Build with the matching MyPHP `870176e8` launcher and PHP bridge.
With MyPHP `1dd5c328` or later, the current document follows your finger. The preview is a direction and, on eligible regular pages, a hostname, not a cached screenshot. Private tabs and URLs with queries or fragments use direction only. Run `testHistoryPreviewIsolation` and capture the held portion with Simulator to compare all three modes.
`testEdgeHistory` also verifies toolbar Reload after crossing back to a scrolled IANA document. Use MyPHP `ab41c259` or later for the iPadOS 27.2 late-reset repair.
Use MyPHP `21a92b11` or later for stable link coordinates after cancellation. `testHistoryPreviewIsolation` checks the web link itself, not just the toolbar, after every rollback.
`testReviewedLinks` and `testReviewedWindow` exercise host-approved link actions on IANA and Selenium. Use the matched MyPHP 2.1.0 CLI and launcher.
Long press an eligible HTTPS link to open it here, in a new tab or in the background, or copy it. This requires the matching MyPHP `3b26abc5` launcher and PHP bridge (after 2.1.0). `testLinkHoldActions` verifies explicit actions; `testPageGestures` checks dismissal, text selection and zoom.
On a loaded iPad page, choose **More → Site Settings** and request desktop, mobile or system default. The active page reloads. Up to 64 exact hosts per profile are remembered across launches until reset. Private choices are separate and temporary. `testSiteDisplay` checks a live HTTPS user-agent echo. Requires the matching MyPHP `e8e85a0c` launcher and PHP.
`testVideoPlayback` and `testPictureInPicture` cover a public direct MP4, the system fullscreen player, and PiP restoration. They do not qualify streaming services or background audio.
An explicit iPad URL load can follow up to eight public HTTPS origin changes on its server GET chain. Web clicks and new windows still require review.
Known OAuth endpoints and common authorization response fields are excluded from automatic iPad history and tab restore. This is a heuristic, not a guarantee against sensitive URLs.
`testHLSPlayback` verifies the Apple BipBop test pattern through the second segment on both simulators. No encrypted media or subscription-service claim.
The iPad target declares background audio for WebKit playback. `testBackgroundAudio` checks the HLS player clock through Home and host suspension, not actual sound or device lock.
On eligible secure regular iPadOS 27+ pages, **Site Settings → Allow One Same-Site Pop-Up (20s)** permits one same-origin scripted window with an opener. Use it only for a trusted site. Not available in private tabs or scriptless mode.
On the standard iPadOS 27+ path, a site reached by one server origin change can submit a same-origin form and return by a bodyless GET to the initiating origin. This does not enable third-party POST forwarding or identify a successful login.
**Open Links Directly in This Tab** allows one displayed source → destination pair, including links activated by the site itself. Use only with trusted sites. Leave the app to reset. No private tabs, new windows or known authorization callbacks.
`testColdPlainLetter` guards against treating an unmodified L as Command-L. Earlier 26.0 runs lost the requested modifier; later passes do not establish a fix.
`testCancelExport` exercises the installed download and Files confirmation without creating a file. The two-origin native tests separately check the redirect chain, final bytes and refusal paths.
Long-press an eligible same-origin link and select **Save Download** to request an export without relying on the site’s download attribute. This uses the same file limits as the toolbar action.
On iPadOS 27+ a provider may present up to three consecutive same-origin POST steps before one GET return to the initiating site. `testPublicLoginPage` checks that GitHub presents account fields in a private tab, without typing or submitting credentials.
Under **Library → History**, confirm **Save new visits on this iPad** to start a fresh persistent list. **Stop saving and clear all history** resets it for all regular profiles; Clear History alone keeps the setting.
**Library → History → Reopen Closed Tab** lists up to ten recent ordinary tabs in the current space. Choose a title and host to open its address afresh. The list is in memory only.
Requesting a mobile or desktop site records the hostname, not the page path. **System Default** removes that preference. It does not persist permission grants.
Typing in the iPad address panel now includes profile favorites, pins in this space, and a host shortcut for repeated visits. Tap a suggestion to use it. These matches stay local and do not appear in private browsing.
**More → Unload Inactive Tabs** releases eligible untouched background visits. The same checks run on iOS memory warnings and after the idle interval (default 30 minutes). Selecting a sleeping row fetches the address again; page state is not saved.
Regular iPad workspaces support up to 48 tab rows. Twelve live WebKit views is a target, not a hard limit when pages are protected. Private workspaces and isolated fixtures retain their 12-tab cap. `testBeyondTwelve` checks a 15-tab round trip.
On a regular eligible iPad page choose More → Share to open system activities with the full committed address.
Inline PDFs stay in WebKit. Find in page searches selectable PDF text; no OCR or local file access.
For eligible regular .pdf pages, More → Save PDF downloads a new copy from the same URL for Files. The server may return different bytes. No private export.
More → Print… opens the iPad system preview on eligible regular HTTPS documents.
To save a web page as PDF: More → Print… → Share in the print panel → Save to Files. No printer required.
Long-press an unlinked image for native WebKit Share, Save to Photos or Copy. Saving may require system consent. Linked images still use link actions.
More → Reading shows a temporary text-only article with adjustable type. Closing returns to the live page. Requires a suitable regular HTML page and the matching MyPHP launcher.
On script-enabled iPadOS 26+, More → Translate Page asks before sending the shown URL to Google Translate in a new tab. Only confirm public URLs. No private, query/fragment, known sign-in or scriptless translation. Results depend on the provider.
External apps can request review with `agcbrowser://example.com/` on iPad. This is a public custom scheme, not a secure callback or a default-browser registration. Only simple public host/path drafts are accepted. Review the HTTPS address and tap Go.
Choose More → Switch Tab to see and close this Space’s regular tabs. Eligible untouched pages get a temporary preview when you open the sheet on that page. Other tabs show a placeholder. Switching Spaces or backgrounding drops these previews. Closing or pinning a tab drops its preview without removing a saved site icon. No preview file is saved.
Use MyPHP `7c395205` for ⌘, (Settings). Regular iPad shortcuts: ⌘1–8 select ordinary tabs, ⌘9 selects the last, ⇧⌘T reopens a closed tab, ⇧⌘N enters Private Browsing, ⌘Y/J open History/Downloads; ⇧⌘J also opens Downloads. Also bound: ⌘S sidebar, ⌘[ and ⌘] navigation, ⌘−/= or +/0 zoom, ⌘G and ⇧⌘G find next/previous, ⌘D pin toggle and ⌘P print where eligible. UIKit or the first responder may intercept shortcuts.
Use secondary click or long press on a Space heading for its full action menu, or on a loaded address for Site Settings and Copy Link. Mouse and trackpad: hover and click native controls, and scroll the tab overview with the pointer over a row. Page gestures remain native WebKit gestures.
Drag a link or selected words onto the sidebar address button to review in a new-tab draft. One simple HTTPS URL or short single-line text only. This does not grant file access or submit the draft.
The iPad address button exposes the host to assistive technology. Switch Tab identifies the current page and offers distinct selection and close buttons. WebKit is excluded from traversal while a modal sheet is active.
A small UTF-8 `.txt` from Files can supply a short single-line draft, not a local file URL. To repeat `testLocalTextDrop`, use a disposable simulator, run `sh scripts/check-ipad-files.sh <UDID> after` before and after, leave the verified Download.txt visible in a floating local Files window clear of the browser address button and set `AGC_TEST_LOCAL_FILE_DROP=1`. Do not submit the draft.
The preview requires the MyPHP scene delegate and only registers its review scheme.
In a regular iPad workspace choose **More → New Temporary Window** or ⌘N. Only the first window writes the saved workspace. Additional windows start empty and use separate temporary website storage. Their tab recovery is off by default. Use UIKit window controls to close them. `AGC_TEST_SCENES=1` enables `testIndependentWindows` on disposable Windowed Apps simulators. No default HTTP(S) registration.
Use **More → Move Tab to Temporary Window** for a settled, eligible regular HTTPS tab with Keep website data off. The live page retains its original transient website session and Back history. It is removed from the saved workspace, not archived, and will not be restored when the temporary window closes. The command does not target existing windows.
On iPad, the first Back after typing another site also remembers the previous reading position where WebKit retained the history entry. `testFirstAddressDeparture` checks the visible section after keyboard dismissal; `testEdgeHistory` also covers edge traversal and reload. With `AGC_TEST_SCENES=1`, add `AGC_TEST_WINDOW_COMMAND=1` to run the independent-window lifecycle test via ⌘N instead of the menu. This is not persistent scroll restoration across process loss.
In an additional window enable **Restore tabs on startup** to retain up to twelve eligible URLs and the selected tab, not that window’s cookies or page history. Disable it to erase the snapshot. UIKit decides which sessions survive. `testReconnectWindows` exercises two independent switches and a process relaunch.
To move an eligible active page to another existing iPad window, hold the trailing tab grip, then drag it onto the other window’s address button. A quick pull still sorts tabs. The page retains its original website session.
**Site Permissions → Block ads and trackers** is on for new WebKit views. It covers the built-in 41-domain list, not arbitrary ad content. A change applies to subsequent requests in that live tab, including after navigation. Reload manually if safe; closing or unloading the view resets the exception. `sh scripts/check-ipad-content.sh <simulator-ID>` probes the production rules without contacting advertisers.
**Site Permissions → Certificate Chain** displays the chain provided for the current secure page, with subject, validity dates in UTC and SHA-256 fingerprints. No exception action. The link is absent when WebKit cannot provide a matching trust object.
When camera or microphone is set to Ask, **Reset Permissions** switches both back to Block on that document. This does not modify system privacy settings.
Choose **More → Password AutoFill…** in a regular window to review iPadOS providers. Website password fields remain native WebKit controls. The OS decides whether suggestions are available. `AGC_TEST_AUTOFILL_SETTINGS=1` enables a Settings round trip without changing a provider. Credential fill/save and passkey sign-in are not certified.
`tests/ipad_webkit_restore.php` checks that saved tab keys survive while live view callback IDs change after workspace restoration.
The preview is not a registered default browser or an approved passkey browser. `test` fixtures only inspect WebAuthn API types on the secure control. The signed-bundle check rejects managed browser, credential-provider and associated-domain declarations; do not add these to the preview.
**Cross-device sync is off.** Do not copy the workspace database via iCloud Drive: it contains device-local consent and may contain history. `tests/ipad_sync_boundary_test.php` reproduces offline conflicts using only temporary synthetic data.
`testReconnectWindows` also verifies address editing in the surviving window after a Home → relaunch cycle. A forced restart with floating windows has produced a black window on the 26.0 simulator, including after Home. For a separate cold-boot check, leave both opted-in test windows open, reboot the simulator, launch the preview and run with `AGC_TEST_SCENES=1 AGC_TEST_AFTER_SIMULATOR_REBOOT=1`. This is not a substitute for the forced restart test.
With MyPHP IOS-WK-87, a validated Range download samples its staged prefix even if WebKit coalesces the last progress update. Pause still needs an actual partial segment; only Files can confirm export.
A download without network activity for 30 seconds fails and releases the staging area. This is not a total duration limit and does not apply while paused or choosing a destination in Files.
The live window registry also protects other connected windows during a partial UIKit session listing. To stage the independent cold-boot check, run `testPrepareWindowReboot` with `AGC_TEST_SCENES=1 AGC_TEST_PREPARE_WINDOW_REBOOT=1` on a disposable preview with both restore switches initially off.
`testAddressAfterHome` requires a visible, tappable software Go key before submitting, both with a retained draft and after opening the editor again. Run with the simulator software keyboard enabled.
The regular workspace can now retire a background start page before its bundled content finishes loading. `tests/ipad_webkit_sleep.php` exercises the 48-row limit, early wake, pending HTTPS protection and teardown. This is not a hard cap on all live network pages.
On iPadOS 26.0, Home can just reveal the desktop while the floating windows remain foreground. If a forced relaunch leaves black windows, try minimizing **both** using their yellow system controls before restarting the app. `testReconnectMinimizedWindows` (`AGC_TEST_SCENES=1`) checks an actual background restart; it does not replace `testReconnectWindows` or prove that foreground termination is safe.
Changing the regular workspace’s idle interval takes effect without relaunching. Never stops the minute check, not the separate memory warning or live-view budget.
In the regular iPad window, open **More → Switch Tab → Unload inactive tabs after**. Choose Never, 15 minutes, 30 minutes (default), 1 hour or 2 hours. This setting does not prevent a memory warning from unloading eligible tabs.
Direct HTTPS tabs no longer load a competing start document. For the optional capacity test run `tests/ipad_webkit_restore.php` with `SIMCTL_CHILD_AGC_TEST_IPAD_HTTPS=1`, `SIMCTL_CHILD_AGC_TEST_VISITS=1` and `SIMCTL_CHILD_MYPHP_TEST_LONG_WEBKIT=1` (MyPHP IOS-WK-90, simulator Embed watchdog 110 seconds rather than 15). Use the same watchdog with `SIMCTL_CHILD_AGC_TEST_IDLE_TICK=1` and `tests/ipad_webkit_sleep.php` to check the real minute timer instead. The capacity test opens one cacheable HTTPS document in 48 separate tabs with distinct fragments, not 48 unrelated sites. With MyPHP `96153ff8` or later the capacity and offline cycle fixtures check weak PHP view and page references **without forcing cyclic GC**. The Embed host also watches native delegates, send blocks, content controllers, views and temporary stores.
`testSplitPanes` checks the actual window-width change after rotation. With windowing enabled, a landscape window can be narrower than the previous portrait window.
`testColdCommand` now requires a submitted example.com navigation and process exit on each pass. Keyboard tests submit via a text newline. `testAddressAfterHome` independently exercises the software Go button. These are simulator checks, not physical key presses.
`testFullWorkspace` uses a clean regular Space with 48 committed HTTPS tabs on alternating example.com and example.org hosts. Allow more than four minutes for this test alone. It tests the signed app at capacity, closing and refilling a slot, returning from Home and selecting both ends with keyboard commands.
To measure download inactivity without a shortened test deadline, use `MYPHP_TEST_DOWNLOAD_DEADLINE=1 bash ../myphp/scripts/check-ios-webkit.sh <iPad-simulator-UDID>` with MyPHP IOS-WK-91 or later. Append `--ios26` on 26.0. This is a loopback simulator test, not an actual system background grant.
When a progress notification lags, an ordinary download can catch up from the partial bytes staged by WebKit. This does not enable pause without a validator, imply a background grant or confirm a save.
`testWebsiteScriptPolicy` checks a public Selenium page without running
any host script. On both 26 and 27 the page’s own click handlers must
change the title and replace the original body text. `testFilesExport` needs `www.selenium.dev` and a clean **On My iPad**
location. It cancels then saves a 14-byte `Download.txt`. Use a
dedicated simulator. Never replace a pre-existing file. Run
`testFilesImport` only after the byte check passes. It selects that
public fixture in the Selenium upload page without submitting the form.
Do not use a simulator containing personal files.

```sh
sh scripts/check-ipad-files.sh "$UDID" before
work=$(mktemp -d)
cp -R tests/ipad-ui "$work/"
xcodebuild test -project "$work/ipad-ui/Workspace.xcodeproj" -scheme Workspace \
  -destination "platform=iOS Simulator,id=$UDID" -parallel-testing-enabled NO \
  -skip-testing:WorkspaceUITests/WorkspaceUITests/testFilesImport \
  -derivedDataPath "$work/build" -resultBundlePath "$work/workspace.xcresult"
sh scripts/check-ipad-files.sh "$UDID" after &&
xcodebuild test -project "$work/ipad-ui/Workspace.xcodeproj" -scheme Workspace \
  -destination "platform=iOS Simulator,id=$UDID" -parallel-testing-enabled NO \
  -only-testing:WorkspaceUITests/WorkspaceUITests/testFilesImport \
  -derivedDataPath "$work/build" -resultBundlePath "$work/selection.xcresult"
xcrun xcresulttool export attachments --path "$work/workspace.xcresult" --output-path "$work/screens"
```

Optional, unmetered network only: the following separate test downloads
**100 MiB** of public OVH speed-test data, backgrounds the app, returns
and cancels Files. It requires an already installed disposable preview,
a visible Download link on the 104,857,600-byte row and a transfer slow
enough to observe progress. It does not save the file.

```sh
xcodebuild test -project "$work/ipad-ui/Workspace.xcodeproj" -scheme Workspace \
  -destination "platform=iOS Simulator,id=$UDID" -parallel-testing-enabled NO \
  -only-testing:WorkspaceUITests/WorkspaceUITests/testBackgroundTransfer \
  GCC_PREPROCESSOR_DEFINITIONS=AGC_TEST_LARGE_TRANSFER=1 \
  -derivedDataPath "$work/transfer-build" -resultBundlePath "$work/transfer.xcresult"
```

Staging rejects location usage keys and background location. For a future built app, also run `php scripts/check-ipad-location.php <path-to-iPad.app>` on macOS to inspect the final Info.plist and localized strings. Before creating a native page the running app also checks for an existing Core Location grant and location declarations. This does not ask for permission, revoke an existing grant, monitor later changes or establish per-site denial.

Stage again after source edits: this creates a clean snapshot under `.myphp/` with the shared PHP sources and catalogs, not the desktop entry, Chromium configuration or user data. The preview is for simulator development, not a device or App Store build.

## Develop the browser prototype

Use the current MyPHP main source checkout with Chromium address/loading/tab/find/download/favicon controls until the next qualified framework release (update both repositories together). The older released 1.213.0 SDK alone does not contain this engine bootstrap. From this project directory, for a sibling checkout named `myphp`:

```sh
php ../myphp/bin/myphp analyze
php ../myphp/bin/myphp test
php ../myphp/bin/myphp run -d macos .
```

Use the actual path of the verified checkout (e.g. a separate Git worktree) if it has another name. The development CLI builds an ad-hoc signed static macOS arm64 bundle and opens it through LaunchServices, following console logs until exit; hot reload, `myphp dev`, production signing and other platforms are not supported yet. The static app uses the packaged framework. Quit the running browser with Cmd+Q before rebuilding; closing a tab is not quitting the app. The CLI refuses to overwrite its running bundle. A forwarded same-profile second launch exits normally. Do not install an older MyPHP Composer dependency for this development run. Debug preview captures sanitized local crash evidence in `App::path(PathName::Cache)/CrashReporter`; automatic private upload is disabled pending explicit consent and a runtime ingestion token. Help > Share Crash Report… can explicitly upload one sanitized report after confirmation, receive and copy its public link (HTTPS interaction pending).

The prototype has a native sidebar, new/close/select tabs, URL or Google keyword search (actual direct/Chinese/English search verified), pending/SPA address synchronization (SPA regression pending), user link foreground/background tab routing (foreground `_blank` observed; URL-first title verified, background regression pending; automatic/native popup denied), back/forward, stop/reload, reload ignoring cache, native page find (Cmd+F, case, count, next/previous; count/highlights observed, automatic scroll blocked by upstream CEF M158 [#4372](https://github.com/chromiumembedded/cef/issues/4372)) and native webpage context menus (page/history, link/image URL actions, copy/edit; developer confirms normal), zoom controls (continuous zoom and partial-page Stop verified; broader controls regression pending). Native downloads now implement explicit Save As, progress/pause/resume/cancel, quarantine verification and a session-only Downloads list on the Library's Downloads page (actual byte progress observed; terminal/control/quarantine pending; keep source tab open while active). Native website favicons use a bounded in-memory origin cache and native sidebar bitmap labels (macOS retest passed). Default Chromium profile now stores website data under Application Support (`App::path(PathName::UserData)/Chromium`); `smoke-profile` passed synthetic persistent/session cookie and LocalStorage restart on a logged-in Mac with real keychain consent after failure in the background session. Production at-rest encryption, stable signing and durable authorization remain pending. Privacy > Clear Current Site Data… confirms and clears native origin storage (six storage types verified in two-origin synthetic smoke; product cancellation and clear verified on macOS; encrypted restart pending); Profiles menu creates, renames and switches independent named native profiles, with stable MyPHP Data IDs, immutable tab ownership and profile-scoped favicons. Same-site isolation/clear and all-profile reset passed actual synthetic tests; developer real-keychain Default/Work creation, switch, new tab and restart passed; rename UI/three-context desktop smoke remain separate. Privacy > Reset All Browser Profiles and Quit… schedules all engine-root removal (profile names retained) only after confirmed normal quit, with explicit next-launch result. Synthetic reset smoke and interactive successful reset/relaunch screenshots passed; cancel UI and duplicate-instance regression remain separate. Quit the old build before upgrading; the old Cache root is left intact. For destructive UI testing, run the debug build with `myphp run -d macos . --profile-fixture=<16 lowercase hex>` (generate a token with `php -r 'echo bin2hex(random_bytes(8));'`). Verify the window title is AGC Browser — Profile Fixture; repeat with the same token to reopen isolated data. Do not reset your normal profile just to test. Profiles > Reset Profile Data… and Delete Profile… target a named store only, close the app normally, then apply disk outcome and catalog acknowledgement on reopen (Default/other profiles kept). Automated product lifecycle: `php tests/profile_lifecycle_smoke.php ../myphp` builds a disposable signed app, drives real BrowserState/Data/CEF quit and restart without clicking the native dialogs; no real profile touched. File > New Private Window (Cmd+Shift+N) creates a distinct temporary CEF context, `[Private]` labels and independent window state; no persistent profile catalog entries. Close releases after pages acknowledge, new private window is empty; saved downloads and external records may remain. Automated `php tests/profile_lifecycle_smoke.php ../myphp private` verifies actual menu-handler ownership, close and restart in a signed isolated app. Physical keyboard/visual and production privacy audit remain separate. Website permission prompts allow/block/cancel camera, microphone, location and notification requests; Privacy > Site Permissions… reads/resets native current-site policy by context. `php tests/profile_lifecycle_smoke.php ../myphp permissions` tests actual packaged hidden-tab dismissal and persisted decisions/reset with synthetic notification choices; developer confirmed actual macOS camera/microphone acquisition and stop; detailed TCC dialog sequence, location grant and notification delivery remain separate. `tests/cef_permission_fixture.php` in MyPHP has a manual /media button (tracks stopped, no upload). HTTP Basic/Digest uses an explicit native secure sign-in dialog (HTTPS/loopback only, no saved app credentials, native per-context session cache), invalid TLS is strictly rejected; no client certificate selection. Secure main-only file inputs use a system chooser for explicit single/multiple regular files, no folder/save mode. Native auth/TLS/actual multipart smoke and packaged auth lifecycle passed; physical login/open-panel interaction remains separate. Spaces (M2.1) uses stable Data IDs, icon/name/profile and active space persistence, independent live tab sets, intentional shared profiles, native space menu and dock, Nook/Arc sidebar-first address/navigation layout with compact host/path address, explicit edit focus and a compact navigation row. Initial real screenshot feedback corrected the navigation overflow and selected dock surface. First Profile selection creates its first space; deleting spaces closes only their tabs, profile deletion blocked while referenced. `php tests/profile_lifecycle_smoke.php ../myphp spaces` passed actual signed two-process isolation and restore. Initial screenshots verified navigation correction; regular empty space now has no phantom tab or center text, New Tab opens Nook v1.7's centered 765pt command palette until URL submitted or an existing live tab selected. Cmd+L opens the same palette prefilled to edit the current page; a clicked sidebar URL opens the separate 440pt anchored panel. Both shrink with the window. Space Actions > Edit Theme Color opens a real live 1–3-color gradient editor with hue puck, wheel, swatches and intensity; each Space persists its own theme. Drag the sidebar seam (164–500pt; 260pt snap; below 82 hides, double-click resets), regular width is restored on restart. Private retains isolated defaults. Three pages of 27 pastel/muted/grayscale presets and a real 56pt texture dial (click grain/sand/denim/tweed, drag amount) persist with each Space, rendered as tiled native chrome. Explicit appearance, wheel/accessibility refinement and haptics remain separate. Local title/URL matches stay within the active Profile; same-profile Space rows switch their owner, arrow keys/Return/Escape and click dismissal work; favorites use a four-column browser-specific sidebar. Favorites and pinned destinations are durable per-space records with actual saved favicon PNG, original URL, lazy reopen, Cmd+D pin toggle and context move/unpin; hover X closes ordinary tabs, minus unloads a live pinned page while retaining its destination, X removes an unloaded pinned item; a pinned row's hover reset and a Favorite's **Edit Pinned Page → Reset to Pinned URL** command return to the original URL without creating another renderer. Unloaded icons/titles are dimmed; pinned items can be organized into persistent nested folders (up to 5 levels, cycle-guarded, alphabetize, collapse/expand, delete subtree) and reordered by dragging across favorites, pinned rows and ordinary tabs; private has no saved destinations. Signed `php tests/profile_lifecycle_smoke.php ../myphp saved` passed real two-process icon/URL/reopen and all profile lifecycle regressions. Revised visual 1:1 comparison, folder/drag/hover close remain separate. Ordinary tabs in regular windows persist across restarts and restore lazily (zero CEF renderers created until activated), with Reopen Closed Tab (Cmd+Shift+T), Copy Current URL (Cmd+Shift+C), Toggle Sidebar (Cmd+S), and Space switching shortcuts (Cmd+Opt+Left/Right, Ctrl+1..9); private windows never persist session tabs. Regular windows also record bounded per-profile local browsing history (never in private windows), searchable via View > History… (Cmd+Y) and matched locally inside the Command Palette and address bar. View > Settings… (Cmd+,) configures the default search engine (Google, DuckDuckGo, Bing, Kagi, Baidu) and startup session restoration; regular windows persist completed/terminated download history (never in private windows). First-launch 4-stage onboarding and File > Import Browser Data… support migrating Spaces, Favorites, Pinned Tabs/Folders, Tabs and History from Arc, Safari exports, and Dia (never reading cookies, passwords or Keychain). Idle background tabs can be hibernated automatically (configurable in Settings, default 30 minutes) or manually via View > Unload Inactive Tabs / tab context menu to release CEF renderers while keeping tab rows intact. configurable search engines, credential management, persistent download history, folders/drag/command palette and full accessibility/permissions remain incomplete. **Do not enter real account passwords or sensitive data in this preview.**

On macOS with the matching MyPHP host, clicking a new-tab link in a Favorite or pinned page without modifiers opens a closeable Peek over the same page. It grows from the click unless Reduce Motion is enabled. It does not add a sidebar tab. In a regular macOS window, switching to another tab can keep one settled Peek alive and muted; selecting its original tab again resumes the same page without reloading. Close (×) ends the preview. Explicit tab-opening shortcuts keep their normal behavior.

On macOS with a MyPHP host that includes CEF-56, right-click a loaded web image and choose **Copy Image** to paste the picture into another app. **Copy Image Address** still copies only the link.

### Import from Chrome or Chromium

Choose **File > Import Browser Data… > Chrome**. Select the source browser’s profile folder (the **Profile Path** shown by `chrome://version` in Chrome), not the parent user-data folder. This reads bookmarks and up to 2,000 recent history URLs into your current Space and profile. **Extensions > Manage Extensions…** also offers this session’s Store listing suggestions for the selected profile. Review each listing and use **Extensions > Install Extension** for Chromium’s permission prompt. No extension code, permissions, cookies or passwords are imported. If the source history database is busy, quit the source browser and retry.

### macOS private-window lifecycle check

Run `php tests/profile_lifecycle_smoke.php ../myphp private` in the normal login environment. The signed probe uses its own identifier and temporary browser data, cache and logs. Do not replace `HOME`: the real macOS keychain still needs the login environment. If the OS asks for consent, pause for the user. Require both in-session and restart success, including zero runtime handles and live handlers. Menu dispatch is automated, not a physical click. The fixture also minimizes Settings and checks that the same window returns for its regular owner. On an unlocked foreground Mac set `AGC_TEST_SETTINGS_FOCUS=1` to require actual key-window ownership. Inactive-session restoration alone does not verify keyboard focus.

### macOS arm64 bundled candidate

With the matching MyPHP checkout and checksum-pinned `codecs-5` archive:

```
python3 scripts/build-bundled-browser.py ../myphp /path/to/cef_binary_158.0.7-codecs-5_macosarm64_minimal.tar.bz2 /new/output
```

Supply `--archive /path/to/uBlock0_1.78.0.chromium.zip --source /path/to/uBlock-1.78.0-source.zip` to use local verified inputs instead of downloading the two upstream files. The signed candidate includes full uBlock Origin (not Lite) and matching source, license and packaging changes. Regular windows wait for filtering before their first web page. Private windows keep the isolated native blocker, not the regular extension. A plain build without those resources does not include uBO. This command does not notarize or publish.

## 开发

AGC Browser 使用 PHP + MyPHP 开发原生浏览器，参考 Arc 与 Nook 的产品交互，独立实现。当前首个实际应用已完成构建，地址栏、独立标签、前后退、刷新、关闭及无头 UI 测试已具备，首次真实桌面 Google 网页截图及启动已通过，侧栏选中样式/原生快捷键待回归。使用当前 MyPHP main 源码 checkout（需包含 Chromium 加载/缩放控制，两个仓库一起更新），通过其 `bin/myphp run -d macos .` 打包运行；不要使用较早的全局 SDK 或 `myphp dev`。当前仅 macOS arm64、ad-hoc 静态开发包，标签不持久化，默认 Google 关键词搜索及地址同步已实现（待真实回归），下载首版已实现（显式保存/进度/控制，待实测），尚未开放可配置搜索引擎、凭据、持久下载历史及完整权限，**不要输入真实账号密码或敏感数据**。详见路线图。

macOS 版使用包含 CEF-56 的 MyPHP 编译后，网页图片右键菜单的「复制图片」可直接粘贴图片；「复制图片地址」仍只复制网址。

- [产品路线图](ROADMAP.md)
- [开发规范](AGENTS.md)
- [技术架构与决策记录](docs/architecture.md)
- [功能与问题修复对照表](docs/development-log.md)
- [MyPHP 标准开发流程](https://github.com/owner888/myphp/blob/main/docs/project-workflow.md)
- [MyPHP](https://github.com/owner888/myphp)

The project's own code is licensed under [MIT](LICENSE). Third-party components will retain their respective licenses and notices. AGC Browser is independent of Arc and Nook.
