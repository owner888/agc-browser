# AGENTS.md — AGC Browser

Read [README.md](README.md), [ROADMAP.md](ROADMAP.md), [docs/architecture.md](docs/architecture.md), and [docs/development-log.md](docs/development-log.md) before making implementation changes. Follow the [MyPHP project workflow](https://github.com/owner888/myphp/blob/main/docs/project-workflow.md). Choose a testable task in the current milestone, verify it, record actual evidence and blockers in the roadmap, and record material decisions in the architecture log before moving on. This project owns the browser application; the reusable Chromium integration lives in [MyPHP](https://github.com/owner888/myphp).

## Rules

1. PHP 8.4+ / 8.5, MyPHP native SwiftUI-style declarative views, Automatic Observation, and MyPHP Data. Use ordinary observed PHP state and stable IDs. Application UI is PHP, not HTML, Electron, Node.js, Qt or Swift helper code.
2. The desktop browser requires Chromium via the optional MyPHP CEF plugin. Never silently substitute a system WebView. Keep browser-specific business logic here and reusable native engine code in MyPHP.
3. Do not grant external web content PHP IPC, database, filesystem or native FFI access. Preserve Chromium sandboxing, certificate validation, explicit permissions and profile isolation. Do not ship an unsupported engine.
4. Use only approved external dependencies. Pin and verify native runtime distributions, keep their licenses/notices, and follow MyPHP's API and documentation for native integration.
5. Independent implementation: do not copy GPL source, icons or branding from Nook or Arc. Use AGC Browser's own identity.
6. Each milestone in the roadmap has explicit acceptance gates. Do not mark untested features as supported. Record actual measurements and limitations.
7. Write small, literal PHP code; no speculative abstractions or silent fallbacks. Build with MyPHP CLI; use headless tests for pure PHP state/views and actual GUI/package tests for browser behavior. Do not use local ADB/device installation on an unattached remote machine.
8. No private paths, credentials, developer identity or real browsing data in repository files or history. Use GitHub noreply author email.
9. Run relevant checks before submission; commit, pull --rebase, then push when requested. Tag only when a release is requested.
10. Update `docs/development-log.md` for each feature, defect and regression: problem, cause, fix, actual verification/platform/commit and pending checks; retain failed attempts. Keep framework and product roadmaps aligned; coordinate against a verified MyPHP release. Do not claim the planned Chromium API exists before it is implemented and tested.
