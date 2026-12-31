#import <XCTest/XCTest.h>

static NSString *const BrowserBundleID = @"com.agc.browser";

@interface WorkspaceUITests : XCTestCase
@end
@implementation WorkspaceUITests
#if AGC_TEST_RUNNER_CONTROL
// Exercise XCTest setup and teardown without launching the browser or requesting any UI events.
- (void)testRunnerEnvironment {
    XCTAssertEqual(UIDevice.currentDevice.userInterfaceIdiom, UIUserInterfaceIdiomPad);
    NSOperatingSystemVersion minimum = {26, 0, 0};
    XCTAssertTrue([NSProcessInfo.processInfo isOperatingSystemAtLeastVersion:minimum]);
}
#endif
- (void)capture:(NSString *)name {
    XCTAttachment *shot = [XCTAttachment attachmentWithScreenshot:XCUIScreen.mainScreen.screenshot];
    shot.name = name; shot.lifetime = XCTAttachmentLifetimeKeepAlways; [self addAttachment:shot];
}
- (XCUIElement *)startSearch:(XCUIApplication *)app {
    return [self button:app named:@"New Tab" chinese:@"新标签页"];
}
// Launch the installed preview with simctl openurl <UDID> agcbrowser://example.com/ before this test.
- (void)testExternalAddress {
    self.continueAfterFailure = NO;
    XCUIApplication *app = [[XCUIApplication alloc] initWithBundleIdentifier:BrowserBundleID];
    XCTSkipIf(app.state == XCUIApplicationStateNotRunning, @"Requires the external-address fixture");
    [app activate];
    XCUIApplication *system = [[XCUIApplication alloc] initWithBundleIdentifier:@"com.apple.springboard"];
    XCUIElement *alert = [system.alerts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label CONTAINS 'AGC Browser'"]].firstMatch;
    if ([alert waitForExistenceWithTimeout:3]) {
        [[alert.buttons matchingPredicate:[NSPredicate predicateWithFormat:@"label IN {'打开', 'Open'}"]].firstMatch tap];
    }
    XCUIElement *field = app.textViews.firstMatch;
    XCTAssertTrue([field waitForExistenceWithTimeout:12]);
    if (!app.keyboards.firstMatch.exists) [field tap];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:8]);
    XCTAssertEqualObjects(field.value, @"https://example.com/");
    XCTAssertFalse(app.buttons[@"Example Domain"].firstMatch.exists);
    [self capture:@"External draft"];
    [app.keyboards.firstMatch.buttons[@"Go"] tap];
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:25]);
    [self capture:@"Confirmed external page"];
}
#if AGC_TEST_SCENES
- (void)floatBrowser:(XCUIApplication *)app {
    XCUIElement *first = app.windows.firstMatch;
    if (first.frame.size.height > 1200) {
        XCUICoordinate *handle = [[first coordinateWithNormalizedOffset:CGVectorMake(1,1)]
                                  coordinateWithOffset:CGVectorMake(-9,-9)];
        [handle pressForDuration:.2 thenDragToCoordinate:[handle coordinateWithOffset:CGVectorMake(-80,-220)]];
    }
}
- (void)closeFloating:(XCUIElement *)second {
    [[[second coordinateWithNormalizedOffset:CGVectorMake(0,0)] coordinateWithOffset:CGVectorMake(40,31)] tap];
    [self capture:@"System controls"];
    XCUIApplication *board = [[XCUIApplication alloc] initWithBundleIdentifier:@"com.apple.springboard"];
    XCUIElement *close = board.buttons[@"Close-button"].firstMatch;
    XCTAssertTrue([close waitForExistenceWithTimeout:5]);
    XCTAssertTrue(CGRectContainsPoint(second.frame, CGPointMake(CGRectGetMidX(close.frame), CGRectGetMidY(close.frame))));
    [close tap];
}
- (void)expandBrowser:(XCUIApplication *)app {
    XCUIApplication *board = [[XCUIApplication alloc] initWithBundleIdentifier:@"com.apple.springboard"];
    XCUIElement *survivor = app.windows.firstMatch;
    [[[survivor coordinateWithNormalizedOffset:CGVectorMake(0,0)] coordinateWithOffset:CGVectorMake(40,31)] tap];
    XCUIElement *zoom = board.buttons[@"Zoom-button"].firstMatch;
    XCTAssertTrue([zoom waitForExistenceWithTimeout:5]);
    XCTAssertTrue(CGRectContainsPoint(survivor.frame, CGPointMake(CGRectGetMidX(zoom.frame), CGRectGetMidY(zoom.frame))));
    [zoom tap];
    NSPredicate *expanded = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *window, NSDictionary *bindings) {
        return window.frame.size.width > 1000 && window.frame.size.height > 1300;
    }];
    [self expectationForPredicate:expanded evaluatedWithObject:survivor handler:nil];
    [self waitForExpectationsWithTimeout:10 handler:nil];
}
- (void)testDragBetweenWindows {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *original = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([original waitForExistenceWithTimeout:25]);
    [self floatBrowser:app];
    [self menu:app choose:@"New Temporary Window" chinese:@"新建临时窗口"];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:12]);
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCUIElement *link = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([link waitForExistenceWithTimeout:24]);
    [link tap];
    XCUIElement *page = app.buttons[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([page waitForExistenceWithTimeout:25]);
    XCUIElement *front = app.windows.firstMatch;
    XCUICoordinate *bar = [[front coordinateWithNormalizedOffset:CGVectorMake(.6,0)] coordinateWithOffset:CGVectorMake(0,12)];
    [bar pressForDuration:.25 thenDragToCoordinate:[bar coordinateWithOffset:CGVectorMake(60,230)]];
    XCUIElement *back = [[app.windows containingType:XCUIElementTypeButton identifier:@"Example Domain"] firstMatch];
    XCUIElement *address = [back.buttons matchingPredicate:[NSPredicate predicateWithFormat:@"label IN {'Address','地址'}"]].firstMatch;
    XCTAssertTrue([address waitForExistenceWithTimeout:6]);
    NSLog(@"Window drag %@ -> %@",NSStringFromCGRect(page.frame),NSStringFromCGRect(address.frame));
    [self capture:@"Before tab drag"];
    XCUICoordinate *grip = [page coordinateWithNormalizedOffset:CGVectorMake(.86,.5)];
    [grip pressForDuration:.8 thenDragToCoordinate:[address coordinateWithNormalizedOffset:CGVectorMake(.5,.5)]
        withVelocity:300 thenHoldForDuration:.75];
    [self capture:@"After tab drag"];
    XCTAssertTrue([back.buttons[@"IANA-managed Reserved Domains"] waitForExistenceWithTimeout:10]);
    XCTAssertEqual([app.buttons matchingIdentifier:@"IANA-managed Reserved Domains"].count, 1);
    XCUIElement *empty = [self startSearch:app];
    XCTAssertTrue([empty waitForExistenceWithTimeout:10]);
    if (!front.buttons[@"Example Domain"].exists) [self closeFloating:front];
    XCTAssertTrue([original waitForExistenceWithTimeout:10]);
    [self press:app named:@"Back" chinese:@"后退"];
    XCTAssertTrue([app.buttons[@"Example Domains"].firstMatch waitForExistenceWithTimeout:15]);
    [self capture:@"Back after tab drag"];
    [self expandBrowser:app];
}
- (void)testMoveLiveWindow {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *original = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([original waitForExistenceWithTimeout:25]);
    [app typeKey:@"t" modifierFlags:XCUIKeyModifierCommand];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:10]);
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCUIElement *link = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    [link tap];
    XCUIElement *title = app.buttons[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([title waitForExistenceWithTimeout:20]);
    [self floatBrowser:app];
    [self menu:app choose:@"Move Tab to Temporary Window" chinese:@"将标签页移至临时窗口"];
    XCUIElement *second = app.windows.firstMatch;
    NSPredicate *separated = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *front, NSDictionary *bindings) {
        return front.buttons[@"IANA-managed Reserved Domains"].exists && !front.buttons[@"Example Domain"].exists
            && original.exists;
    }];
    [self expectationForPredicate:separated evaluatedWithObject:second handler:nil];
    [self waitForExpectationsWithTimeout:12 handler:nil];
    XCUICoordinate *bar = [[second coordinateWithNormalizedOffset:CGVectorMake(.6,0)] coordinateWithOffset:CGVectorMake(0,12)];
    [bar pressForDuration:.25 thenDragToCoordinate:[bar coordinateWithOffset:CGVectorMake(60,115)]];
    XCTAssertEqual([app.buttons matchingIdentifier:@"IANA-managed Reserved Domains"].count, 1);
    [self capture:@"Moved live page"];
    [self press:app named:@"Back" chinese:@"后退"];
    XCTAssertTrue([second.buttons[@"Example Domains"] waitForExistenceWithTimeout:12]);
    XCTAssertTrue([link waitForExistenceWithTimeout:10]);
    [self capture:@"History after move"];
    [link tap];
    XCTAssertTrue([second.buttons[@"IANA-managed Reserved Domains"] waitForExistenceWithTimeout:15]);
    [self closeFloating:second];
    XCTAssertTrue([title waitForNonExistenceWithTimeout:10]);
    XCTAssertTrue([original waitForExistenceWithTimeout:8]);
    [self expandBrowser:app];
}
- (XCUIApplication *)prepareWindowPair {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:25]);
    [self toggleRestore:app from:NO];
    [self floatBrowser:app];
    [self menu:app choose:@"New Temporary Window" chinese:@"新建临时窗口"];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:12]);
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCUIElement *front = app.windows.firstMatch;
    XCTAssertTrue([front.buttons[@"Example Domains"] waitForExistenceWithTimeout:25]);
    [self toggleRestore:app from:NO];
    [self capture:@"Before reconnect"];
    return app;
}
#if AGC_TEST_PREPARE_WINDOW_REBOOT
// A fixture setup, not a substitute for the forced-restart test.
- (void)testPrepareWindowReboot {
    [self prepareWindowPair];
}
#endif
// Home can just move a floating group to the screen edges, leaving it foreground.
- (void)testReconnectMinimizedWindows {
    XCUIApplication *app = [self prepareWindowPair];
    XCUIApplication *board = [[XCUIApplication alloc] initWithBundleIdentifier:@"com.apple.springboard"];
    for (NSString *title in @[@"Example Domains", @"Example Domain"]) {
        XCUIElement *window = [app.windows containingType:XCUIElementTypeButton identifier:title].firstMatch;
        XCTAssertTrue([window waitForExistenceWithTimeout:10]);
        [[[window coordinateWithNormalizedOffset:CGVectorMake(0,0)] coordinateWithOffset:CGVectorMake(40,31)] tap];
        XCUIElement *minimize = board.buttons[@"Minimize-button"].firstMatch;
        XCTAssertTrue([minimize waitForExistenceWithTimeout:5]);
        XCTAssertTrue(CGRectContainsPoint(window.frame, CGPointMake(CGRectGetMidX(minimize.frame), CGRectGetMidY(minimize.frame))));
        [minimize tap];
        XCTAssertTrue([minimize waitForNonExistenceWithTimeout:5]);
    }
    XCTAssertTrue([app waitForState:XCUIApplicationStateRunningBackground timeout:10] ||
                  app.state == XCUIApplicationStateRunningBackgroundSuspended);
    [app terminate];
    XCTAssertTrue([app waitForState:XCUIApplicationStateNotRunning timeout:10]);
    [app launch];
    [self verifyReconnectedWindows:app];
}
- (void)testReconnectWindows {
#if AGC_TEST_AFTER_SIMULATOR_REBOOT
    // Resume the same two opted-in fixtures after a simulator shutdown and boot.
    self.continueAfterFailure = NO;
    XCUIApplication *app = [[XCUIApplication alloc] initWithBundleIdentifier:BrowserBundleID];
    [app activate];
#else
    XCUIApplication *app = [self prepareWindowPair];
    // Deliberately exercise the foreground restart hazard even if Home only reveals the desktop.
    [XCUIDevice.sharedDevice pressButton:XCUIDeviceButtonHome];
    XCUIApplication *board = [[XCUIApplication alloc] initWithBundleIdentifier:@"com.apple.springboard"];
    XCTAssertTrue([board.icons.firstMatch waitForExistenceWithTimeout:10]);
    [app launch];
#endif
    [self verifyReconnectedWindows:app];
}
- (void)verifyReconnectedWindows:(XCUIApplication *)app {
    XCUIElement *front = app.windows.firstMatch;
    XCTAssertTrue([front waitForExistenceWithTimeout:15]);
    [self capture:@"After reconnect"];
    XCTAssertTrue([app.buttons[@"Example Domains"].firstMatch waitForExistenceWithTimeout:25]);
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:25]);
    XCTAssertFalse(front.buttons[@"Example Domains"].exists && front.buttons[@"Example Domain"].exists);
    [self capture:@"Restored independent windows"];
    NSString *first = front.buttons[@"Example Domain"].exists ? @"Example Domain" : @"Example Domains";
    NSString *last = [first isEqualToString:@"Example Domain"] ? @"Example Domains" : @"Example Domain";
    [self toggleRestore:app from:YES];
    [self closeFloating:front];
    XCTAssertTrue([app.buttons[first].firstMatch waitForNonExistenceWithTimeout:10]);
    XCTAssertTrue([front.buttons[last] waitForExistenceWithTimeout:10]);
    [self capture:@"Surviving restored window"];
    [self press:app named:@"Address" chinese:@"地址"];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:8]);
    NSString *domain = [last isEqualToString:@"Example Domain"] ? @"example.com" : @"iana.org";
    XCTAssertTrue([app.textViews.firstMatch.value containsString:domain]);
    [self capture:@"Restored window input"];
    [app launch];
    XCTAssertTrue([front.buttons[last] waitForExistenceWithTimeout:25]);
    XCTAssertFalse(app.buttons[first].firstMatch.exists);
    [self capture:@"Remaining session only"];
    [self toggleRestore:app from:YES];
    if (front.frame.size.height < 1200) [self expandBrowser:app];
}
- (void)testMatchedWorkspace {
    XCUIApplication *app = [self openPreview];
    XCUIElement *window = app.windows.firstMatch;
    XCUICoordinate *handle = [[window coordinateWithNormalizedOffset:CGVectorMake(1,1)]
                               coordinateWithOffset:CGVectorMake(-9,-9)];
    [handle pressForDuration:.2 thenDragToCoordinate:[handle coordinateWithOffset:CGVectorMake(-84,-365)]];
    @try {
        XCTAssertTrue([app.buttons[@"Hide Sidebar"] waitForExistenceWithTimeout:6]);
        NSLog(@"PARITY SIZE %@",NSStringFromCGRect(window.frame));
        XCTAssertGreaterThan(window.frame.size.width, 600);
        for (NSString *step in @[@"empty", @"menu", @"draft"]) {
            if ([step isEqual:@"menu"]) {
                [self press:app named:@"Actions" chinese:@"操作"];
                XCTAssertTrue([[self button:app named:@"New Space" chinese:@"新建空间"] waitForExistenceWithTimeout:5]);
            }
            if ([step isEqual:@"draft"]) {
                [[window coordinateWithNormalizedOffset:CGVectorMake(.86,.34)] tap];
                XCTAssertTrue([[self button:app named:@"New Space" chinese:@"新建空间"] waitForNonExistenceWithTimeout:5]);
                [[self startSearch:app] tap];
                XCTAssertTrue([app.keyboards.firstMatch.buttons[@"Go"] waitForExistenceWithTimeout:10]);
            }
            XCTAttachment *shot = [XCTAttachment attachmentWithScreenshot:window.screenshot];
            shot.name = step; shot.lifetime = XCTAttachmentLifetimeKeepAlways; [self addAttachment:shot];
        }
    } @finally {
        [[window coordinateWithNormalizedOffset:CGVectorMake(.95,.21)] tap];
        if (window.frame.size.height < 1200) [self expandBrowser:app];
    }
}
- (void)testIndependentWindows {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:25]);
    [self floatBrowser:app];
#if AGC_TEST_WINDOW_COMMAND
    [app typeKey:@"n" modifierFlags:XCUIKeyModifierCommand];
#else
    [self menu:app choose:@"New Temporary Window" chinese:@"新建临时窗口"];
#endif
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:12]);
    [self capture:@"Second window"];
    XCUIElement *original = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([original waitForExistenceWithTimeout:7]);
    XCUIElement *second = app.windows.firstMatch;
    XCTAssertFalse(second.buttons[@"Example Domain"].exists);
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:10]);
    [app typeText:@"iana.org/help/example-domains"];
    [app.keyboards.firstMatch.buttons[@"Go"] tap];
    XCUIElement *iana = second.buttons[@"Example Domains"].firstMatch;
    XCTAssertTrue([iana waitForExistenceWithTimeout:24]);
    XCTAssertTrue(original.exists);
    [self capture:@"Two sites"];
    [self menu:app choose:@"Private Browsing" chinese:@"无痕浏览"];
    XCUIElement *privateClose = [self button:app named:@"Close Private Tabs" chinese:@"关闭无痕标签页"];
    XCTAssertTrue([privateClose waitForExistenceWithTimeout:8]);
    XCTAssertFalse(iana.exists);
    [self capture:@"Private second"];
    XCTAssertTrue(original.exists);
    [self closeFloating:second];
    XCTAssertTrue([privateClose waitForNonExistenceWithTimeout:8]);
    XCTAssertTrue([app.windows.firstMatch.buttons[@"Example Domain"] waitForExistenceWithTimeout:8]);
    XCTAssertTrue(original.hittable);
    [self capture:@"First survives"];
    [self expandBrowser:app];
    [self press:app named:@"Address" chinese:@"地址"];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:10]);
    XCTAssertTrue([app.textViews.firstMatch.value containsString:@"example.com"]);
}
#endif
- (void)testStartPalette {
    XCUIApplication *app = [self openPreview];
    XCUIElement *search = [self startSearch:app];
    XCTAssertFalse(app.keyboards.firstMatch.exists);
    XCTAssertTrue(search.hittable);
    XCTAssertEqualWithAccuracy(search.frame.size.height, 36, 1);
    XCTAssertLessThan(CGRectGetMaxX(search.frame) - CGRectGetMinX(app.frame), 264);
    [self capture:@"Native start"];
    [search tap];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:8]);
    XCTAssertTrue(search.exists);
    [self capture:@"Start palette"];
    [app typeText:@"example.com"];
    [app.keyboards.firstMatch.buttons[@"Go"] tap];
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:25]);
    XCTAssertTrue(search.exists);
    [self checkSidebarDock:app];
}
- (void)checkSidebarDock:(XCUIApplication *)app {
    XCUIElement *library = [self button:app named:@"Library" chinese:@"资料库"];
    XCUIElement *create = [self button:app named:@"Actions" chinese:@"操作"];
    XCTAssertTrue([create waitForExistenceWithTimeout:5]);
    CGRect page = app.webViews.firstMatch.frame;
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    XCTAssertLessThanOrEqual(CGRectGetMaxX(address.frame), CGRectGetMinX(page));
    XCTAssertGreaterThanOrEqual(CGRectGetHeight(address.frame), 44);
    XCUIElement *space = [self dockItem:app named:@"Personal"];
    for (XCUIElement *item in @[library, space, create]) {
        XCTAssertTrue(item.hittable);
        XCTAssertGreaterThanOrEqual(item.frame.size.width, 44);
        XCTAssertGreaterThanOrEqual(item.frame.size.height, 44);
    }
    XCTAssertEqualWithAccuracy(CGRectGetMidX(space.frame),
                               (CGRectGetMidX(library.frame) + CGRectGetMidX(create.frame)) / 2, 1);
    XCTAssertLessThan(CGRectGetMaxX(library.frame), CGRectGetMinX(create.frame));
    XCTAssertLessThanOrEqual(CGRectGetMaxX(create.frame), CGRectGetMinX(page));
    XCTAssertEqualWithAccuracy(CGRectGetMidY(library.frame), CGRectGetMidY(create.frame), 1);
    XCTAssertGreaterThan(CGRectGetMidY(create.frame), CGRectGetMaxY(page) - 84);
    NSLog(@"Dock %@ / %@ page %@", NSStringFromCGRect(library.frame), NSStringFromCGRect(create.frame),
          NSStringFromCGRect(page));
}
- (void)testAppIdentity {
    XCUIApplication *app = [self openPreview];
    XCUIApplication *board = [[XCUIApplication alloc] initWithBundleIdentifier:@"com.apple.springboard"];
    [XCUIDevice.sharedDevice pressButton:XCUIDeviceButtonHome];
    XCUIElement *icon = board.icons[@"AGC Browser"].firstMatch;
    XCTAssertTrue([icon waitForExistenceWithTimeout:10]);
    XCTAssertTrue(icon.hittable);
    [self capture:@"AGC Browser on Home Screen"];
    [icon tap];
    XCTAssertTrue([app waitForState:XCUIApplicationStateRunningForeground timeout:12]);
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:10]);
    [self capture:@"AGC Browser reopened"];
}
- (void)testWorkspace {
    self.continueAfterFailure = NO;
    XCUIDevice *device = XCUIDevice.sharedDevice;
    device.orientation = UIDeviceOrientationPortrait;
    XCUIApplication *app = [[XCUIApplication alloc] initWithBundleIdentifier:BrowserBundleID];
    [app launch];
    XCUIElement *intro = [self startSearch:app];
    XCTAssertTrue([intro waitForExistenceWithTimeout:10]);
    [self capture:@"New tab"];
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    [address tap];
    XCUIElement *keyboard = app.keyboards.firstMatch;
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
    XCTAssertTrue([keyboard.keys[@".com"] waitForExistenceWithTimeout:5]);
    [app typeText:@"example.com"];
    XCUIElement *go = keyboard.buttons[@"Go"];
    NSPredicate *ready = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *key, NSDictionary *bindings) {
        return key.exists && key.hittable;
    }];
    [self expectationForPredicate:ready evaluatedWithObject:go handler:nil];
    [self waitForExpectationsWithTimeout:10 handler:nil];
    [self capture:@"Web search keyboard"];
    [go tap];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:5]);
    XCTAssertEqualWithAccuracy(app.buttons[@"Example Domain"].firstMatch.frame.size.height, 36, 1);
    [self capture:@"HTTPS"];
    XCUIElement *hide = app.buttons[@"Hide Sidebar"];
    XCUIElement *show = app.buttons[@"Show Sidebar"];
    device.orientation = UIDeviceOrientationLandscapeLeft;
    XCTAssertTrue([hide waitForExistenceWithTimeout:10]);
    XCTAssertGreaterThan(app.frame.size.width, app.frame.size.height);
    XCTAssertTrue(body.exists);
    [self checkSidebarDock:app];
    [self capture:@"Landscape"];
    [hide tap];
    XCTAssertTrue([show waitForExistenceWithTimeout:10]);
    device.orientation = UIDeviceOrientationPortrait;
    XCTAssertTrue([show waitForExistenceWithTimeout:10]);
    XCTAssertGreaterThan(app.frame.size.height, app.frame.size.width);
    [show tap];
    XCTAssertTrue([hide waitForExistenceWithTimeout:10]);
    XCTAssertTrue(body.exists);
    [self capture:@"Portrait return"];
    [[self button:app named:@"New Tab" chinese:@"新标签页"] tap];
    XCTAssertTrue([intro waitForExistenceWithTimeout:10]);
    [self capture:@"Tab selection"];
    [app.buttons[@"Example Domain"].firstMatch tap];
    XCTAssertTrue([body waitForExistenceWithTimeout:10]);
    [[self button:app named:@"Close Tab" chinese:@"关闭标签页"] tap];
    XCTAssertTrue([intro waitForExistenceWithTimeout:10]);
    XCTAssertFalse(app.buttons[@"Example Domain"].exists);
    [self capture:@"After close"];
}
- (XCUIElement *)button:(XCUIApplication *)app named:(NSString *)en chinese:(NSString *)zh {
    return [app.buttons matchingPredicate:[NSPredicate predicateWithFormat:@"label IN %@", @[en,zh]]].firstMatch;
}
- (void)testOverlay {
    self.continueAfterFailure = NO;
    XCUIDevice.sharedDevice.orientation = UIDeviceOrientationPortrait;
    XCUIApplication *app = [[XCUIApplication alloc] initWithBundleIdentifier:BrowserBundleID];
    [app launch];
    XCUIElement *intro = [self startSearch:app];
    XCTAssertTrue([intro waitForExistenceWithTimeout:18]);
    [self capture:@"Dock"];
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    [address tap];
    XCUIElement *keyboard = app.keyboards.firstMatch;
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
    [app typeText:@"www.iana.org/help/example-domains"];
    XCUIElement *panel = [self button:app named:@"Address Search Panel" chinese:@"地址搜索面板"];
    NSPredicate *expanded = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *element, NSDictionary *bindings) {
        return element.exists && element.frame.size.height > 90;
    }];
    [self expectationForPredicate:expanded evaluatedWithObject:panel handler:nil];
    [self waitForExpectationsWithTimeout:10 handler:nil];
    [self capture:@"Suggestions"];
    // Tap the part of the first suggestion extending beyond the sidebar.
    XCUICoordinate *suggestion = [panel coordinateWithNormalizedOffset:CGVectorMake(.82, .72)];
    XCTAssertGreaterThan(suggestion.screenPoint.x, CGRectGetMaxX(address.frame));
    [suggestion tap];
    XCUIElement *link = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:6]);
    [self capture:@"Document"];
    // The first tap at this link must only dismiss the popover.
    [[self button:app named:@"More" chinese:@"更多"] tap];
    XCUIElement *choice = [self button:app named:@"Private Browsing" chinese:@"无痕浏览"];
    XCTAssertTrue([choice waitForExistenceWithTimeout:6]);
    [link tap];
    XCTAssertTrue([choice waitForNonExistenceWithTimeout:6]);
    XCTAssertTrue(app.buttons[@"Example Domains"].firstMatch.exists);
    [link tap];
    XCTAssertTrue([app.buttons[@"IANA-managed Reserved Domains"].firstMatch waitForExistenceWithTimeout:18]);
    [self capture:@"Web link"];
}
- (void)testActionsDismissAndPrivateTabs {
    XCUIApplication *app = [self openPreview];
    XCUIElement *intro = [self startSearch:app];
    XCTAssertTrue([intro waitForExistenceWithTimeout:18]);
    [self capture:@"Dock"];
    XCUIElement *actions = [self button:app named:@"Actions" chinese:@"操作"];
    XCTAssertTrue([actions waitForExistenceWithTimeout:6]);
    [actions tap];
    XCUIElement *start = [self button:app named:@"Private Browsing" chinese:@"无痕浏览"];
    XCTAssertFalse(start.exists);
    XCUIElement *folder = [self button:app named:@"New Folder" chinese:@"新建文件夹"];
    XCUIElement *easel = [self button:app named:@"New Easel" chinese:@"新建画板"];
    XCTAssertTrue([folder waitForExistenceWithTimeout:6]);
    XCTAssertTrue(folder.hittable && easel.hittable);
    XCTAssertEqualWithAccuracy(folder.frame.size.width, 214, 1);
    XCTAssertEqualWithAccuracy(CGRectGetMidY(easel.frame) - CGRectGetMidY(folder.frame), 52, .5);
    [self capture:@"Actions"];
    [[app coordinateWithNormalizedOffset:CGVectorMake(.8, .3)] tap];
    XCTAssertTrue([folder waitForNonExistenceWithTimeout:5]);
    [self press:app named:@"More" chinese:@"更多"];
    XCTAssertTrue([start waitForExistenceWithTimeout:6]);
    XCTAssertFalse(folder.exists);
    [self capture:@"Browser tools"];
    [start tap];
    XCUIElement *close = [self button:app named:@"Close Private Tabs" chinese:@"关闭无痕标签页"];
    XCTAssertTrue([close waitForExistenceWithTimeout:10]);
    [self capture:@"Private"];
    [close tap];
    XCTAssertTrue([actions waitForExistenceWithTimeout:10]);
    XCTAssertTrue([intro waitForExistenceWithTimeout:8]);
}
- (void)testSharedLaunch {
    self.continueAfterFailure = NO;
    XCUIDevice.sharedDevice.orientation = UIDeviceOrientationLandscapeLeft;
    XCUIApplication *app = [[XCUIApplication alloc] initWithBundleIdentifier:BrowserBundleID];
    [app launch];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:15]);
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:12]);
    XCTAssertTrue([app.keyboards.firstMatch.buttons[@"Go"] waitForExistenceWithTimeout:10]);
    XCTAssertEqual(app.webViews.count, 0);
    [self capture:@"Launch palette"];
    [[app coordinateWithNormalizedOffset:CGVectorMake(0.95,0.24)] tap];
    XCTAssertTrue([[self button:app named:@"Address Search Panel" chinese:@"地址搜索面板"] waitForNonExistenceWithTimeout:6]);
    XCTAssertTrue([app.keyboards.firstMatch waitForNonExistenceWithTimeout:6]);
    XCTAssertEqual(app.webViews.count, 0);
    [self capture:@"Empty workspace"];
}
- (void)testSidebarParity {
    XCUIApplication *app = [self openPreview];
    XCUIDevice.sharedDevice.orientation = UIDeviceOrientationLandscapeLeft;
    XCUIElement *toggle = app.buttons[@"Hide Sidebar"].firstMatch;
    XCTAssertTrue([toggle waitForExistenceWithTimeout:10]);
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    XCTAssertTrue([address waitForExistenceWithTimeout:8]);
    XCTAssertLessThan(CGRectGetMaxX(address.frame) - CGRectGetMinX(app.frame), 264);
    XCUIElement *reload = [self button:app named:@"Reload" chinese:@"重新载入"];
    XCTAssertTrue([reload waitForExistenceWithTimeout:6]);
    CGFloat reloadX = CGRectGetMidX(reload.frame);
    XCTAssertEqualWithAccuracy(reloadX - CGRectGetMinX(app.windows.firstMatch.frame), 240, 1);
    [self capture:@"Sidebar"];
    [self navigate:app to:@"example.com"];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    for (NSArray *labels in @[@[@"Reload",@"重新载入"], @[@"Find in page",@"在页面中查找"], @[@"Close Tab",@"关闭标签页"]]) {
        XCUIElement *command = [self button:app named:labels[0] chinese:labels[1]];
        XCTAssertTrue([command waitForExistenceWithTimeout:5], @"%@",labels[0]);
        XCTAssertLessThanOrEqual(CGRectGetMaxX(command.frame)-CGRectGetMinX(app.frame), 260.5);
        XCTAssertLessThan(CGRectGetMidY(command.frame), CGRectGetMinY(address.frame));
    }
    XCTAssertEqualWithAccuracy(CGRectGetMidX(reload.frame), reloadX, .5);
    XCUIElement *back = [self button:app named:@"Back" chinese:@"后退"];
    XCUIElement *forward = [self button:app named:@"Forward" chinese:@"前进"];
    XCTAssertEqualWithAccuracy(CGRectGetMidX(forward.frame), reloadX - 34, 1);
    XCTAssertEqualWithAccuracy(CGRectGetMidX(back.frame), reloadX - 68, 1);
    [self capture:@"Active sidebar"];
    [toggle tap];
    XCTAssertTrue([app.buttons[@"Show Sidebar"] waitForExistenceWithTimeout:10]);
    XCTAssertTrue(body.exists);
    [self capture:@"Hidden sidebar"];
    [app.buttons[@"Show Sidebar"] tap];
    XCTAssertTrue([toggle waitForExistenceWithTimeout:10]);
    XCTAssertTrue(body.exists);
}
- (void)testSharedFavoriteDrop {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *tab = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([tab waitForExistenceWithTimeout:25]);
    XCUIElement *add = [self button:app named:@"Add to Favorites" chinese:@"添加到收藏"];
    XCTAssertTrue([add waitForExistenceWithTimeout:8]);
    XCTAssertGreaterThan(add.frame.size.height, 80);
    [self capture:@"Before favorite drop"];
    [[tab coordinateWithNormalizedOffset:CGVectorMake(.86,.5)] pressForDuration:0.12 thenDragToCoordinate:
        [add coordinateWithNormalizedOffset:CGVectorMake(.5,.5)]];
    [self capture:@"After favorite drop"];
    XCTAssertTrue([add waitForNonExistenceWithTimeout:6]);
    XCUIElement *tile = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([tile waitForExistenceWithTimeout:5]);
    [tile pressForDuration:1.0];
    [self press:app named:@"Remove Favorite" chinese:@"移除收藏"];
    XCTAssertTrue([add waitForExistenceWithTimeout:8]);
}
- (void)testNewTabDraft {
    XCUIApplication *app = [self openPreview];
    XCUIElement *newTab = [self startSearch:app];
    XCTAssertEqual(app.webViews.count, 0);
    XCTAssertFalse([self button:app named:@"Search or enter address" chinese:@"搜索或输入地址"].exists);
    [self capture:@"Empty"];
    [newTab tap];
    XCUIElement *keyboard = app.keyboards.firstMatch;
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
    [self capture:@"New tab draft"];
    [app typeText:@"example.com"];
    [self submitAddress:keyboard];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [self capture:@"Example"];
    NSUInteger webElements = app.webViews.count;
    [newTab tap];
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
    [[app coordinateWithNormalizedOffset:CGVectorMake(0.95,0.24)] tap];
    XCTAssertTrue([[self button:app named:@"Address Search Panel" chinese:@"地址搜索面板"] waitForNonExistenceWithTimeout:6]);
    XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:10]);
    XCTAssertTrue(body.exists);
    XCTAssertEqual(app.webViews.count, webElements);
    [self capture:@"Cancelled"];
    [self press:app named:@"Close Tab" chinese:@"关闭标签页"];
    XCTAssertTrue([body waitForNonExistenceWithTimeout:8]);
    XCTAssertTrue(newTab.exists);
    XCTAssertEqual(app.webViews.count, 0);
}
- (void)testSharedWelcome {
    self.continueAfterFailure = NO;
    XCUIApplication *app = [[XCUIApplication alloc] initWithBundleIdentifier:BrowserBundleID];
    [app launch];
    [self capture:@"Welcome"];
    [self press:app named:@"Get Started" chinese:@"开始使用"];
    [self press:app named:@"DuckDuckGo" chinese:@"DuckDuckGo"];
    [self capture:@"Choose engine"];
#if AGC_TEST_WINDOW_RESIZE
    XCUIElement *window = app.windows.firstMatch;
    [self resize:window by:-560];
    @try {
        XCTAssertLessThan(window.frame.size.width, 417);
        XCUIElement *first = app.buttons[@"Google"].firstMatch;
        XCUIElement *last = app.buttons[@"Baidu"].firstMatch;
        XCTAssertTrue([last waitForExistenceWithTimeout:5] && last.hittable && first.hittable);
        XCTAssertGreaterThan(CGRectGetMidY(last.frame), CGRectGetMidY(first.frame));
        [last tap];
        [self capture:@"Narrow engines"];
    } @finally {
        [self resize:window by:560];
    }
    [self capture:@"Expanded engines"];
#endif
    [self press:app named:@"Back" chinese:@"后退"];
    [self press:app named:@"Get Started" chinese:@"开始使用"];
    [self press:app named:@"Google" chinese:@"Google"];
    [self press:app named:@"Continue" chinese:@"继续"];
    [self press:app named:@"Start browsing" chinese:@"开始浏览"];
    XCTAssertTrue([[self button:app named:@"New Tab" chinese:@"新标签页"] waitForExistenceWithTimeout:10]);
    [app terminate];
    [app launch];
    XCTAssertTrue([[self button:app named:@"New Tab" chinese:@"新标签页"] waitForExistenceWithTimeout:10]);
    [self capture:@"Returning workspace"];
}
- (XCUIApplication *)openPreview {
    self.continueAfterFailure = NO;
    XCUIDevice.sharedDevice.orientation = UIDeviceOrientationPortrait;
    XCUIApplication *app = [[XCUIApplication alloc] initWithBundleIdentifier:BrowserBundleID];
    [app launch];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:20]);
    XCUIElement *keyboard = app.keyboards.firstMatch;
    if ([keyboard waitForExistenceWithTimeout:4]) {
        // The keyboard moves the palette while the scene is settling. Dismiss
        // in the outer document margin, not near the moving search field.
        XCUIElement *panel = [self button:app named:@"Address Search Panel" chinese:@"地址搜索面板"];
        XCTAssertTrue([panel waitForExistenceWithTimeout:6]);
        XCUICoordinate *outside = [[app.windows.firstMatch coordinateWithNormalizedOffset:CGVectorMake(1,.16)]
                                    coordinateWithOffset:CGVectorMake(-8,0)];
        XCTAssertGreaterThan(outside.screenPoint.x, CGRectGetMaxX(panel.frame));
        [outside tap];
        XCTAssertTrue([panel waitForNonExistenceWithTimeout:6]);
        XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:6]);
    }
    return app;
}
- (void)submitAddress:(XCUIElement *)keyboard {
    XCUIElement *go = keyboard.buttons[@"Go"].firstMatch;
    NSPredicate *usable = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *key, NSDictionary *bindings) {
        return keyboard.exists && !CGRectIsEmpty(keyboard.frame) && key.exists && key.hittable;
    }];
    [self expectationForPredicate:usable evaluatedWithObject:go handler:nil];
    [self waitForExpectationsWithTimeout:10 handler:nil];
    [go tap];
}
- (void)navigate:(XCUIApplication *)app to:(NSString *)address {
    XCUIElement *keyboard = app.keyboards.firstMatch;
    if (!keyboard.exists) {
        [[self button:app named:@"Address" chinese:@"地址"] tap];
    }
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
    [app typeText:address];
    [self submitAddress:keyboard];
    XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:8]);
}
- (void)menu:(XCUIApplication *)app choose:(NSString *)title chinese:(NSString *)zh {
    if ([@[@"New Space", @"New Folder", @"New Easel", @"New Boost", @"New Split", @"New Tab"] containsObject:title]) {
        [self press:app named:@"Actions" chinese:@"操作"];
    } else {
        [self press:app named:@"More" chinese:@"更多"];
    }
    XCUIElement *choice = [self button:app named:title chinese:zh];
    XCTAssertTrue([choice waitForExistenceWithTimeout:8]);
    [choice tap];
}
- (void)press:(XCUIApplication *)app named:(NSString *)title chinese:(NSString *)zh {
    XCUIElement *button = [self button:app named:title chinese:zh];
    XCTAssertTrue([button waitForExistenceWithTimeout:10]);
    [button tap];
}
- (void)testWebsiteData {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"httpbingo.org/cookies/set?agc_fixture=one"];
    XCUIElement *payload = [app.webViews.staticTexts matchingPredicate:[NSPredicate predicateWithFormat:@"label CONTAINS 'cookies'"]].firstMatch;
    XCTAssertTrue([payload waitForExistenceWithTimeout:24]);
    [self menu:app choose:@"Website Data" chinese:@"网站数据"];
    XCUIElement *remove = [self button:app named:@"Remove stored data for httpbingo.org?" chinese:@"移除 httpbingo.org 存储的数据？"];
    XCTAssertTrue([remove waitForExistenceWithTimeout:8]);
    XCTAssertTrue([app.otherElements matchingPredicate:[NSPredicate predicateWithFormat:@"label BEGINSWITH 'httpbingo.org Cookie'"]].firstMatch.exists);
    [self capture:@"Website data"];
    [remove tap];
    XCTAssertTrue([[self button:app named:@"Cancel" chinese:@"取消"] waitForExistenceWithTimeout:8]);
    [self capture:@"Confirm site removal"];
    [self press:app named:@"Cancel" chinese:@"取消"];
    XCTAssertTrue([remove waitForExistenceWithTimeout:8]);
    [remove tap];
    [self press:app named:@"Clear Site Data" chinese:@"清除网站数据"];
    XCTAssertTrue([remove waitForNonExistenceWithTimeout:8]);
    [self press:app named:@"Done" chinese:@"完成"];
    [self menu:app choose:@"Website Data" chinese:@"网站数据"];
    [self press:app named:@"Refresh" chinese:@"刷新"];
    XCUIElement *empty = [app.staticTexts matchingPredicate:[NSPredicate predicateWithFormat:@"label IN {'No results found','没有找到结果'}"]].firstMatch;
    XCTAssertTrue([empty waitForExistenceWithTimeout:8]);
    XCTAssertFalse(remove.exists);
    [self capture:@"After removal"];
    [self press:app named:@"Done" chinese:@"完成"];
    [self menu:app choose:@"Clear Site Data…" chinese:@"清除网站数据…"];
    XCTAssertTrue([[self button:app named:@"Clear" chinese:@"清除"] waitForExistenceWithTimeout:8]);
    [self capture:@"Confirm clear"];
    [self press:app named:@"Cancel" chinese:@"取消"];
    XCTAssertTrue([payload waitForExistenceWithTimeout:6]);
    // Only run on a disposable preview with no retained profile.
    [self menu:app choose:@"Clear Site Data…" chinese:@"清除网站数据…"];
    [self press:app named:@"Clear" chinese:@"清除"];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:15]);
    XCTAssertFalse(payload.exists);
}
- (void)testCertificateChain {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:25]);
    [self menu:app choose:@"Site Permissions…" chinese:@"网站权限…"];
    [self press:app named:@"Certificate Chain" chinese:@"证书链"];
    XCUIElementQuery *rows = [app.otherElements matchingPredicate:
        [NSPredicate predicateWithFormat:@"label CONTAINS 'UTC SHA-256'"]];
    XCUIElement *sha = rows.firstMatch;
    XCTAssertTrue([sha waitForExistenceWithTimeout:8]);
    XCTAssertTrue([sha.label containsString:@"example.com"]);
    XCTAssertTrue(rows.count >= 2);
    for (XCUIElement *row in rows.allElementsBoundByIndex) {
        NSString *hex = [[[row.label componentsSeparatedByString:@"SHA-256 "] lastObject]
            stringByReplacingOccurrencesOfString:@" " withString:@""];
        XCTAssertTrue([[NSPredicate predicateWithFormat:@"SELF MATCHES '[0-9A-F]{64}'"] evaluateWithObject:hex]);
    }
    [self capture:@"Certificate chain"];
    [self press:app named:@"Done" chinese:@"完成"];
    XCTAssertTrue([sha waitForNonExistenceWithTimeout:6]);
}
- (void)testTrackerBlocking {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:22]);
    XCUIElement *toggle = [app.switches matchingPredicate:[NSPredicate predicateWithFormat:
        @"label IN {'Block ads and trackers','拦截广告和跟踪器'}"]].firstMatch;
    for (int i = 0; i < 3; ++i) {
        [self menu:app choose:@"Site Permissions…" chinese:@"网站权限…"];
        XCTAssertTrue([toggle waitForExistenceWithTimeout:7]);
        XCTAssertEqual([toggle.value boolValue], i != 1);
        if (i == 0) [self capture:@"Blocking active"];
        if (i == 1) [self capture:@"Temporary exception"];
        if (i < 2) [toggle tap];
        [self press:app named:@"Done" chinese:@"完成"];
        XCTAssertTrue([toggle waitForNonExistenceWithTimeout:7]);
    }
}
- (void)testDocumentPermissions {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [self menu:app choose:@"Site Permissions…" chinese:@"网站权限…"];
    XCUIElement *done = [self button:app named:@"Done" chinese:@"完成"];
    XCTAssertTrue([done waitForExistenceWithTimeout:8]);
    [self capture:@"Permissions"];
    XCUIElementQuery *blocks = [app.buttons matchingPredicate:[NSPredicate predicateWithFormat:@"label IN {'Block','阻止'}"]];
    XCUIElementQuery *asks = [app.buttons matchingPredicate:[NSPredicate predicateWithFormat:@"label IN {'Ask','询问'}"]];
    XCTAssertEqual(blocks.count, 2);
    XCTAssertEqual(asks.count, 2);
    XCUIElement *camera = [asks elementBoundByIndex:0];
    XCUIElement *mic = [asks elementBoundByIndex:1];
    BOOL standard = NSProcessInfo.processInfo.operatingSystemVersion.majorVersion >= 27;
    XCTAssertTrue([blocks elementBoundByIndex:0].selected && [blocks elementBoundByIndex:1].selected);
    NSArray *location = standard ? @[@"Block", @"阻止"] : @[@"System", @"跟随系统"];
    NSPredicate *locationLabel = [NSPredicate predicateWithFormat:@"label IN %@", location];
    XCTAssertTrue([app.staticTexts matchingPredicate:locationLabel].firstMatch.exists);
    XCTAssertEqual(camera.enabled, standard);
    XCTAssertEqual(mic.enabled, standard);
    if (standard) {
        [camera tap];
        XCTAssertTrue(camera.selected && !mic.selected);
        [mic tap];
        XCTAssertTrue(camera.selected && mic.selected);
        XCUIElement *reset = [self button:app named:@"Reset Permissions" chinese:@"重置权限"];
        XCTAssertTrue([reset waitForExistenceWithTimeout:5]);
        [self capture:@"Both ask"];
        [reset tap];
        XCTAssertTrue([reset waitForNonExistenceWithTimeout:5]);
        XCTAssertTrue([blocks elementBoundByIndex:0].selected && [blocks elementBoundByIndex:1].selected);
        [done tap];
        [self menu:app choose:@"Site Permissions…" chinese:@"网站权限…"];
        XCTAssertTrue([done waitForExistenceWithTimeout:8]);
        XCTAssertTrue([blocks elementBoundByIndex:0].selected && [blocks elementBoundByIndex:1].selected);
        [self capture:@"Explicit reset"];
        [camera tap];
        [mic tap];
        [[blocks elementBoundByIndex:0] tap];
        XCTAssertTrue(!camera.selected && mic.selected);
        [self capture:@"Microphone ask"];
        [done tap];
        [self menu:app choose:@"Site Permissions…" chinese:@"网站权限…"];
        XCTAssertTrue([done waitForExistenceWithTimeout:8]);
        XCTAssertTrue(!camera.selected && mic.selected);
    }
    [XCUIDevice.sharedDevice pressButton:XCUIDeviceButtonHome];
    XCTAssertTrue([app waitForState:XCUIApplicationStateRunningBackground timeout:10] ||
                  app.state == XCUIApplicationStateRunningBackgroundSuspended);
    [app activate];
    XCTAssertTrue([app waitForState:XCUIApplicationStateRunningForeground timeout:12]);
    XCTAssertTrue([done waitForNonExistenceWithTimeout:6]);
    XCTAssertTrue([body waitForExistenceWithTimeout:6]);
    [self menu:app choose:@"Site Permissions…" chinese:@"网站权限…"];
    XCTAssertTrue([done waitForExistenceWithTimeout:8]);
    XCTAssertTrue([blocks elementBoundByIndex:0].selected && [blocks elementBoundByIndex:1].selected);
    [self capture:@"Reset permissions"];
    [done tap];
    XCTAssertTrue([body waitForExistenceWithTimeout:6]);
}
- (NSArray<NSValue *> *)paneFrames:(XCUIApplication *)app {
    // UIKit can expose nested WebView elements for the same native frame.
    NSMutableOrderedSet *frames = [NSMutableOrderedSet orderedSet];
    for (XCUIElement *web in app.webViews.allElementsBoundByIndex) {
        [frames addObject:[NSValue valueWithCGRect:web.frame]];
    }
    XCTAssertEqual(frames.count, 2);
    NSValue *a = frames.firstObject, *b = frames.lastObject;
    return CGRectGetMinX(a.CGRectValue) < CGRectGetMinX(b.CGRectValue) ? @[a,b] : @[b,a];
}
- (void)testSplitPanes {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *example = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([example waitForExistenceWithTimeout:25]);
    [self menu:app choose:@"New Split" chinese:@"新建分屏"];
    XCUIElement *intro = [self button:app named:@"Search or enter address" chinese:@"搜索或输入地址"];
    XCTAssertTrue([intro waitForExistenceWithTimeout:12]);
    [intro tap];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:8]);
    [app typeText:@"www.iana.org/help/example-domains"];
    [app.keyboards.firstMatch.buttons[@"Go"] tap];
    XCTAssertTrue([app.keyboards.firstMatch waitForNonExistenceWithTimeout:8]);
    XCUIElement *iana = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([iana waitForExistenceWithTimeout:25]);
    XCTAssertTrue(example.exists);
    NSArray *frames = [self paneFrames:app];
    CGRect left = [frames[0] CGRectValue], right = [frames[1] CGRectValue];
    XCTAssertEqualWithAccuracy(left.size.width, right.size.width, 2);
    XCTAssertGreaterThan(CGRectGetMinX(right), CGRectGetMaxX(left));
    [self capture:@"Split before"];
    CGFloat x = (CGRectGetMaxX(left) + CGRectGetMinX(right)) / 2;
    XCUICoordinate *origin = [app coordinateWithNormalizedOffset:CGVectorMake(0,0)];
    XCUICoordinate *divider = [origin coordinateWithOffset:CGVectorMake(x, CGRectGetMidY(left))];
    [divider pressForDuration:0.1 thenDragToCoordinate:[divider coordinateWithOffset:CGVectorMake(100,0)]];
    frames = [self paneFrames:app];
    CGFloat width = [frames[0] CGRectValue].size.width;
    XCTAssertEqualWithAccuracy(width - left.size.width, 100, 3);
    CGFloat total = width + [frames[1] CGRectValue].size.width;
    CGFloat ratio = width / total;
    CGFloat portrait = app.windows.firstMatch.frame.size.width;
    [self capture:@"Split resized"];
    XCUIDevice.sharedDevice.orientation = UIDeviceOrientationLandscapeLeft;
    XCTAssertTrue([iana waitForExistenceWithTimeout:8]);
    XCTAssertTrue(example.exists);
    frames = [self paneFrames:app];
    // iPadOS can restore a narrower floating window when rotating a zoomed one.
    // The two regular layouts should gain or lose precisely the window's width delta.
    CGFloat rotated = [frames[0] CGRectValue].size.width;
    CGFloat combined = rotated + [frames[1] CGRectValue].size.width;
    CGFloat landscape = app.windows.firstMatch.frame.size.width;
    NSLog(@"Split window %.1f -> %.1f, pane total %.1f -> %.1f", portrait, landscape, total, combined);
    XCTAssertGreaterThan(fabs(landscape - portrait), 2);
    XCTAssertEqualWithAccuracy(combined - total, landscape - portrait, 2);
    XCTAssertEqualWithAccuracy(rotated / combined, ratio, .015);
    [self capture:@"Split landscape"];
    XCUIDevice.sharedDevice.orientation = UIDeviceOrientationPortrait;
    XCTAssertTrue([example waitForExistenceWithTimeout:8]);
    frames = [self paneFrames:app];
    XCTAssertEqualWithAccuracy([frames[0] CGRectValue].size.width, width, 2);
    [self press:app named:@"Close Split Pane" chinese:@"关闭这一侧"];
    XCTAssertTrue([example waitForNonExistenceWithTimeout:8]);
    XCTAssertTrue(iana.exists);
    [self capture:@"Split survivor"];
}
- (XCUIElement *)cancelExport:(XCUIApplication *)app {
    [self navigate:app to:@"www.selenium.dev/selenium/web/downloads/download.html"];
    XCUIElement *file = app.webViews.links[@"File 1"].firstMatch;
    XCTAssertTrue([file waitForExistenceWithTimeout:25]);
    [file tap];
    [self press:app named:@"Save Download" chinese:@"保存下载"];
    XCUIElement *save = [self button:app named:@"Save" chinese:@"保存"];
    XCTAssertTrue([save waitForExistenceWithTimeout:20]);
    [self capture:@"Export confirmation"];
    [self press:app named:@"Cancel" chinese:@"取消"];
    XCTAssertTrue([save waitForNonExistenceWithTimeout:10]);
    XCTAssertTrue([file waitForExistenceWithTimeout:10]);
    return file;
}
- (void)testLinkMenuExport {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.selenium.dev/selenium/web/downloads/download.html"];
    XCUIElement *file = app.webViews.links[@"File 1"].firstMatch;
    XCTAssertTrue([file waitForExistenceWithTimeout:25]);
    [file pressForDuration:1.0];
    XCUIElement *save = [self button:app named:@"Save" chinese:@"保存"];
    XCTAssertFalse(save.exists);
    [self capture:@"Download action"];
    [self linkAction:app en:@"Save Download" zh:@"保存下载"];
    XCTAssertTrue([save waitForExistenceWithTimeout:20]);
    [self press:app named:@"Cancel" chinese:@"取消"];
    XCTAssertTrue([save waitForNonExistenceWithTimeout:10]);
    XCTAssertTrue([file waitForExistenceWithTimeout:10]);
}

- (void)testCancelExport {
    XCUIApplication *app = [self openPreview];
    [self cancelExport:app];
    [self capture:@"Cancelled export"];
}
- (void)testFilesExport {
    XCUIApplication *app = [self openPreview];
    XCUIElement *file = [self cancelExport:app];
    XCUIElement *save = [self button:app named:@"Save" chinese:@"保存"];
    [file tap];
    [self press:app named:@"Save Download" chinese:@"保存下载"];
    XCTAssertTrue([save waitForExistenceWithTimeout:20]);
    // Never save to a cloud provider or accept an overwrite prompt.
    XCUIElement *local = [app.otherElements matchingPredicate:[NSPredicate predicateWithFormat:
        @"identifier BEGINSWITH 'DOC.browsingRoot Source: com.apple.FileProvider.LocalStorage,'"]].firstMatch;
    XCTAssertTrue([local waitForExistenceWithTimeout:10]);
    [self capture:@"Local Files export"];
    [save tap];
    XCTAssertTrue([save waitForNonExistenceWithTimeout:12]);
    XCTAssertTrue([local waitForNonExistenceWithTimeout:12]);
    XCTAssertFalse(app.alerts.firstMatch.exists);
    XCTAssertTrue([file waitForExistenceWithTimeout:12]);
    [self capture:@"Returned to website"];
}
- (void)testFilesImport {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.selenium.dev/selenium/web/upload.html"];
    XCUIElement *prompt = app.webViews.staticTexts[@"Enter a file to upload:"].firstMatch;
    XCTAssertTrue([prompt waitForExistenceWithTimeout:25]);
    [self capture:@"File input"];
    XCUIElement *input = [app.webViews.buttons matchingPredicate:[NSPredicate predicateWithFormat:
        @"label IN {'Choose Files','Choose File','选取文件'}"]].firstMatch;
    XCTAssertTrue([input waitForExistenceWithTimeout:8]);
    id empty = input.value;
    [input tap];
    [self press:app named:@"Cancel" chinese:@"取消"];
    XCUIElement *cancel = [self button:app named:@"Cancel" chinese:@"取消"];
    XCTAssertTrue([cancel waitForNonExistenceWithTimeout:8]);
    XCTAssertEqualObjects(empty, input.value);
    [input tap];
    XCUIElement *local = [app.cells matchingPredicate:[NSPredicate predicateWithFormat:@"label IN {'On My iPad','我的iPad'}"]].firstMatch;
    XCTAssertTrue([local waitForExistenceWithTimeout:12]);
    [local tap];
    XCUIElement *root = [app.otherElements matchingPredicate:[NSPredicate predicateWithFormat:
        @"identifier BEGINSWITH 'DOC.browsingRoot Source: com.apple.FileProvider.LocalStorage,'"]].firstMatch;
    XCTAssertTrue([root waitForExistenceWithTimeout:8]);
    // Disposable simulator, public 14-byte fixture only. Never press Submit.
    XCUIElement *sample = app.cells[@"Download, txt"].firstMatch;
    XCTAssertTrue([sample waitForExistenceWithTimeout:10]);
    XCTAssertTrue([sample.label hasSuffix:@", 14 字节"] || [sample.label hasSuffix:@", 14 bytes"]);
    [sample tap];
    [self capture:@"Local provider"];
    [self press:app named:@"Open" chinese:@"打开"];
    XCTAssertTrue([root waitForNonExistenceWithTimeout:10]);
    NSPredicate *chosen = [NSPredicate predicateWithFormat:@"value CONTAINS 'Download.txt'"];
    [self expectationForPredicate:chosen evaluatedWithObject:input handler:nil];
    [self waitForExpectationsWithTimeout:10 handler:nil];
    [self capture:@"File chosen"];
    XCTAssertTrue(prompt.exists);
}
- (void)backgroundAndRelaunch:(XCUIApplication *)app {
    [XCUIDevice.sharedDevice pressButton:XCUIDeviceButtonHome];
    XCTAssertTrue([app waitForState:XCUIApplicationStateRunningBackground timeout:10] ||
                  app.state == XCUIApplicationStateRunningBackgroundSuspended);
    [app terminate];
    XCTAssertTrue([app waitForState:XCUIApplicationStateNotRunning timeout:10]);
    [app launch];
}
- (void)toggleRestore:(XCUIApplication *)app from:(BOOL)enabled {
    [self press:app named:@"More" chinese:@"更多"];
    XCUIElement *restore = [app.switches matchingPredicate:[NSPredicate predicateWithFormat:
        @"label IN {'Restore tabs on startup','启动时恢复标签页'}"]].firstMatch;
    XCTAssertTrue([restore waitForExistenceWithTimeout:8]);
    XCTAssertEqual([restore.value boolValue], enabled);
    [[restore coordinateWithNormalizedOffset:CGVectorMake(.13,.5)] tap];
    NSPredicate *changed = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *item, NSDictionary *bindings) {
        return item.exists && [item.value boolValue] != enabled;
    }];
    [self expectationForPredicate:changed evaluatedWithObject:restore handler:nil];
    [self waitForExpectationsWithTimeout:6 handler:nil];
    [[app.windows.firstMatch coordinateWithNormalizedOffset:CGVectorMake(.9,.32)] tap];
    XCTAssertTrue([restore waitForNonExistenceWithTimeout:6]);
}
#if AGC_TEST_DAILY_BROWSING
// Run each daily case against a fresh simulator installation of the ordinary Release bundle.
- (XCUIApplication *)openDailyWorkspace {
    self.continueAfterFailure = NO;
    XCUIDevice.sharedDevice.orientation = UIDeviceOrientationPortrait;
    XCUIApplication *app = [[XCUIApplication alloc] initWithBundleIdentifier:BrowserBundleID];
    [app launch];
    [self press:app named:@"Get Started" chinese:@"开始使用"];
    [self press:app named:@"DuckDuckGo" chinese:@"DuckDuckGo"];
    [self press:app named:@"Continue" chinese:@"继续"];
    [self press:app named:@"Start browsing" chinese:@"开始浏览"];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:15]);
    XCTAssertEqual(app.webViews.count, 0);
    return app;
}

- (void)testDailyKeywordResult {
    XCUIApplication *app = [self openDailyWorkspace];
    [self navigate:app to:@"!ddg IANA example domains"];
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    NSPredicate *searchHost = [NSPredicate predicateWithFormat:@"value == 'html.duckduckgo.com'"];
    NSPredicate *ianaHost = [NSPredicate predicateWithFormat:@"value IN {'www.iana.org', 'iana.org'}"];
    XCUIElement *result = [app.webViews.links matchingPredicate:[NSPredicate predicateWithFormat:
        @"label BEGINSWITH[c] 'Example Domains' OR label BEGINSWITH[c] 'IANA-managed Reserved Domains'"]].firstMatch;
    [self expectationForPredicate:searchHost evaluatedWithObject:address handler:nil];
    [self waitForExpectationsWithTimeout:20 handler:nil];
    XCTAssertTrue([result waitForExistenceWithTimeout:30], @"Expected an actual Example Domains result, not just a provider page");
    [self capture:@"Keyword results"];
    NSLog(@"AGC-467 keyword result visible");
    [result tap];
    // DuckDuckGo can rank the reserved-domains article above the example-domains index.
    XCUIElement *iana = [app.webViews.staticTexts matchingPredicate:[NSPredicate predicateWithFormat:
        @"label IN {'Example Domains', 'IANA-managed Reserved Domains'}"]].firstMatch;
    XCUIElement *offer = [self button:app named:@"Open Link" chinese:@"打开链接"];
    if ([offer waitForExistenceWithTimeout:5]) {
        [offer tap];
        [self linkAction:app en:@"Open" zh:@"打开"];
    }
    [self expectationForPredicate:ianaHost evaluatedWithObject:address handler:nil];
    [self waitForExpectationsWithTimeout:20 handler:nil];
    XCTAssertTrue([iana waitForExistenceWithTimeout:18], @"Expected the IANA document reached via the search result");
    [self capture:@"Result destination"];
    [self press:app named:@"Back" chinese:@"后退"];
    [self expectationForPredicate:searchHost evaluatedWithObject:address handler:nil];
    [self waitForExpectationsWithTimeout:18 handler:nil];
    XCTAssertTrue([result waitForExistenceWithTimeout:12]);
    [self press:app named:@"Forward" chinese:@"前进"];
    [self expectationForPredicate:ianaHost evaluatedWithObject:address handler:nil];
    [self waitForExpectationsWithTimeout:18 handler:nil];
    XCTAssertTrue([iana waitForExistenceWithTimeout:12]);
    NSLog(@"AGC-467 result navigation and round trip verified");
}

- (void)testDailyNavigationRestore {
    XCUIApplication *app = [self openDailyWorkspace];
    [self navigate:app to:@"example.com"];
    XCUIElement *example = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([example waitForExistenceWithTimeout:25]);
    [self navigate:app to:@"www.selenium.dev/selenium/web/javascriptPage.html"];
    XCUIElement *before = app.webViews.staticTexts[@"What's for dinner?"].firstMatch;
    XCUIElement *after = app.webViews.staticTexts[@"Fish and chips!"].firstMatch;
    XCTAssertTrue([before waitForExistenceWithTimeout:25]);
    [self press:app named:@"Back" chinese:@"后退"];
    XCTAssertTrue([example waitForExistenceWithTimeout:18]);
    [self press:app named:@"Forward" chinese:@"前进"];
    XCTAssertTrue([before waitForExistenceWithTimeout:18]);
    NSLog(@"AGC-467 history verified");

    [app.webViews.links[@"Update a div"].firstMatch tap];
    XCTAssertTrue([after waitForExistenceWithTimeout:8]);
    XCTAssertFalse(before.exists);
    [self press:app named:@"Reload" chinese:@"重新载入"];
    XCTAssertTrue([before waitForExistenceWithTimeout:25]);
    XCTAssertFalse(after.exists, @"Reload must undo the transient document edit");
    [self capture:@"Reloaded document"];
    NSLog(@"AGC-467 reload verified by document reset");

    [self toggleRestore:app from:NO];
    [self press:app named:@"New Tab" chinese:@"新标签页"];
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCUIElement *iana = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([iana waitForExistenceWithTimeout:25]);
    XCUIElement *seleniumTab = app.buttons[@"Testing Javascript"].firstMatch;
    XCTAssertTrue([seleniumTab waitForExistenceWithTimeout:8]);
    [seleniumTab tap];
    XCTAssertTrue([before waitForExistenceWithTimeout:18]);
    [app.webViews.links[@"Update a div"].firstMatch tap];
    XCTAssertTrue([after waitForExistenceWithTimeout:8]);
    [XCUIDevice.sharedDevice pressButton:XCUIDeviceButtonHome];
    XCTAssertTrue([app waitForState:XCUIApplicationStateRunningBackground timeout:10] ||
                  app.state == XCUIApplicationStateRunningBackgroundSuspended);
    [app activate];
    XCTAssertTrue([after waitForExistenceWithTimeout:20], @"Foreground return must keep the live page state");
    [self capture:@"Live document after Home"];
    NSLog(@"AGC-467 foreground return verified");

    [self backgroundAndRelaunch:app];
    XCTAssertTrue([before waitForExistenceWithTimeout:25], @"Cold restore must select the saved page, without carrying over transient DOM state");
    XCTAssertFalse(after.exists);
    XCUIElement *ianaTab = app.buttons[@"Example Domains"].firstMatch;
    XCTAssertTrue([ianaTab waitForExistenceWithTimeout:8]);
    [ianaTab tap];
    XCTAssertTrue([iana waitForExistenceWithTimeout:25], @"The second saved tab must also reopen its document");
    // WebKit can expose AX before its first visible paint. Wait for the toolbar's
    // settled Reload action, not the transient Stop action in that first frame.
    XCUIElement *reload = [self button:app named:@"Reload" chinese:@"重新载入"];
    NSPredicate *settled = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *control, NSDictionary *bindings) {
        return control.exists && control.enabled && control.hittable && iana.hittable;
    }];
    [self expectationForPredicate:settled evaluatedWithObject:reload handler:nil];
    [self waitForExpectationsWithTimeout:15 handler:nil];
    [self capture:@"Two restored tabs"];
    NSLog(@"AGC-467 selected and secondary tabs restored");
}
#endif

- (void)testWorkspaceRelaunch {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *example = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([example waitForExistenceWithTimeout:25]);
    [self toggleRestore:app from:NO];
    [self menu:app choose:@"New Split" chinese:@"新建分屏"];
    XCUIElement *intro = [self button:app named:@"Search or enter address" chinese:@"搜索或输入地址"];
    XCTAssertTrue([intro waitForExistenceWithTimeout:12]);
    [intro tap];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:8]);
    [app typeText:@"www.iana.org/help/example-domains"];
    [app.keyboards.firstMatch.buttons[@"Go"] tap];
    XCTAssertTrue([app.keyboards.firstMatch waitForNonExistenceWithTimeout:8]);
    XCUIElement *iana = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([iana waitForExistenceWithTimeout:25]);
    [self capture:@"Before background"];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([example waitForExistenceWithTimeout:25]);
    XCTAssertTrue([iana waitForExistenceWithTimeout:25]);
    [self paneFrames:app];
    [self capture:@"Restored split"];
    [self toggleRestore:app from:YES];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:20]);
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:10]);
    XCTAssertEqual(app.webViews.count, 0);
    XCTAssertFalse(example.exists || iana.exists);
    [self capture:@"Restore disabled"];
}
#if AGC_TEST_LARGE_TRANSFER
// Dedicated unmetered simulator only. Keep this 100 MiB case out of routine smoke runs.
- (void)testBackgroundTransfer {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"lil1-rbx.speedtest.network.ovh.net/files/"];
    XCUIElement *size = [app.webViews.staticTexts matchingPredicate:[NSPredicate predicateWithFormat:
        @"label CONTAINS '104,857,600'"]].firstMatch;
    XCTAssertTrue([size waitForExistenceWithTimeout:30]);
    XCUIElement *link = nil;
    CGRect label = size.frame;
    for (XCUIElement *candidate in [app.webViews.links matchingIdentifier:@"Download"].allElementsBoundByIndex) {
        if (fabs(CGRectGetMidY(candidate.frame) - CGRectGetMidY(label)) <= 5) {
            XCTAssertNil(link);
            link = candidate;
        }
    }
    XCTAssertNotNil(link);
    [link tap];
    [self press:app named:@"Save Download" chinese:@"保存下载"];
    XCUIElement *pause = [self button:app named:@"Pause" chinese:@"暂停"];
    XCTAssertTrue([pause waitForExistenceWithTimeout:25]);
    [self capture:@"Active download"];
    [XCUIDevice.sharedDevice pressButton:XCUIDeviceButtonHome];
    XCTAssertTrue([app waitForState:XCUIApplicationStateRunningBackground timeout:10]);
    [app activate];
    XCTAssertTrue([app waitForState:XCUIApplicationStateRunningForeground timeout:12]);
    XCUIElement *save = [self button:app named:@"Save" chinese:@"保存"];
    XCTAssertTrue([save waitForExistenceWithTimeout:120]);
    [self capture:@"Foreground Files"];
    [app.buttons[@"Cancel"].firstMatch tap];
    XCTAssertTrue([save waitForNonExistenceWithTimeout:10]);
    XCTAssertTrue([size waitForExistenceWithTimeout:10]);
    XCTAssertTrue([pause waitForNonExistenceWithTimeout:6]);
}
#endif
// WebKit's website decision, not a system privacy grant. Exercise only
// denial on these public local-preview samples, never Allow.
- (void)denyMedia:(BOOL)video {
    XCTSkipIf(NSProcessInfo.processInfo.operatingSystemVersion.majorVersion < 27, @"26 does not allow media prompts");
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:video ? @"webrtc.github.io/samples/src/content/getusermedia/gum/"
                               : @"webrtc.github.io/samples/src/content/getusermedia/volume/"];
    XCUIElement *request = app.webViews.buttons[video ? @"Open camera" : @"Start"].firstMatch;
    XCTAssertTrue([request waitForExistenceWithTimeout:25]);
    [self menu:app choose:@"Site Permissions…" chinese:@"网站权限…"];
    XCUIElementQuery *asks = [app.buttons matchingPredicate:[NSPredicate predicateWithFormat:@"label IN {'Ask','询问'}"]];
    XCUIElement *ask = [asks elementBoundByIndex:video ? 0 : 1];
    NSPredicate *shown = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *item, NSDictionary *bindings) {
        return item.exists && item.hittable && item.enabled;
    }];
    [self expectationForPredicate:shown evaluatedWithObject:ask handler:nil];
    [self waitForExpectationsWithTimeout:8 handler:nil];
    [ask tap];
    XCTAssertTrue(ask.selected);
    XCTAssertFalse([asks elementBoundByIndex:video ? 1 : 0].selected);
    [self press:app named:@"Done" chinese:@"完成"];
    [request tap];
    XCUIElement *alert = app.alerts.firstMatch;
    XCTAssertTrue([alert waitForExistenceWithTimeout:12]);
    XCTAssertTrue([alert.label containsString:@"webrtc.github.io"]);
    XCTAssertTrue([alert.label containsString:video ? @"camera" : @"microphone"] ||
                  [alert.label containsString:video ? @"摄像头" : @"麦克风"]);
    [self capture:video ? @"Camera request" : @"Microphone request"];
    XCUIElement *deny = [alert.buttons matchingPredicate:[NSPredicate predicateWithFormat:
        @"label IN {\"Don't Allow\",'Don’t Allow','不允许'}"]].firstMatch;
    XCTAssertTrue([deny waitForExistenceWithTimeout:6]);
    [deny tap];
    XCTAssertTrue([alert waitForNonExistenceWithTimeout:8]);
    if (video) {
        XCUIElement *denied = [app.webViews.staticTexts matchingPredicate:
            [NSPredicate predicateWithFormat:@"label CONTAINS 'NotAllowedError'"]].firstMatch;
        XCTAssertTrue([denied waitForExistenceWithTimeout:10]);
        [self capture:@"Camera refused"];
    }
}
- (void)testWebKitCameraDecision {
    [self denyMedia:YES];
}
- (void)testWebKitMicrophoneDecision {
    [self denyMedia:NO];
}
- (void)testWebsiteScriptPolicy {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.selenium.dev/selenium/web/javascriptPage.html"];
    XCUIElement *change = app.webViews.links[@"Change the page title!"].firstMatch;
    XCUIElement *update = app.webViews.links[@"Update a div"].firstMatch;
    XCUIElement *before = app.webViews.staticTexts[@"What's for dinner?"].firstMatch;
    XCUIElement *after = app.webViews.staticTexts[@"Fish and chips!"].firstMatch;
    XCTAssertTrue([change waitForExistenceWithTimeout:25]);
    XCTAssertTrue(before.exists && !after.exists);
    [change tap];
    [update tap];
    XCUIElement *title = app.buttons[@"Changed"].firstMatch;
    XCTAssertTrue([title waitForExistenceWithTimeout:8]);
    // Assert the result of the page's own synchronous click handlers, not
    // host evaluation and not just a timeout waiting for script output.
    XCTAssertTrue([after waitForExistenceWithTimeout:8]);
    XCTAssertFalse(before.exists);
    [self capture:@"Website script policy"];
}

- (void)editCommand:(XCUIApplication *)app en:(NSString *)en zh:(NSString *)zh {
    XCUIElement *item = [app.menuItems matchingPredicate:[NSPredicate predicateWithFormat:@"label IN %@", @[en, zh]]].firstMatch;
    XCTAssertTrue([item waitForExistenceWithTimeout:5], @"Missing %@", en);
    [item tap];
}
// Cover both a focused draft across Home and a fresh edit after returning.
- (void)testAddressAfterHome {
    XCUIApplication *app = [self openPreview];
    XCUIElement *keyboard = app.keyboards.firstMatch;
    XCUIElement *editor = app.textViews.firstMatch;
    XCUIApplication *board = [[XCUIApplication alloc] initWithBundleIdentifier:@"com.apple.springboard"];
    [self press:app named:@"Address" chinese:@"地址"];
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
    [app typeText:@"example"];
    XCTAssertEqualObjects(editor.value, @"example");
    [self capture:@"Draft before Home"];
    for (NSUInteger round = 0; round < 2; ++round) {
        [XCUIDevice.sharedDevice pressButton:XCUIDeviceButtonHome];
        XCTAssertTrue([board.icons.firstMatch waitForExistenceWithTimeout:10]);
        [app activate];
        XCTAssertTrue([app waitForState:XCUIApplicationStateRunningForeground timeout:10]);
        if (round) [self press:app named:@"Address" chinese:@"地址"];
        XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
        [self capture:round ? @"Reopened editor" : @"Returned to draft"];
        if (!round) {
            XCTAssertEqualObjects(editor.value, @"example");
            [app typeText:@".com"];
            XCTAssertEqualObjects(editor.value, @"example.com");
        } else {
            XCTAssertTrue([editor.value containsString:@"example.com"]);
        }
        [self submitAddress:keyboard];
        XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:10]);
        XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:25]);
    }
    [self capture:@"Home return submitted"];
}

- (void)testAddressEditing {
    XCUIApplication *app = [self openPreview];
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    [address tap];
    XCUIElement *keyboard = app.keyboards.firstMatch;
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
    [app typeText:@"example.com"];
    [address pressForDuration:0.9];
    [self capture:@"Address editing"];
    [self editCommand:app en:@"Select All" zh:@"全选"];
    [self editCommand:app en:@"Copy" zh:@"复制"];
    [address pressForDuration:0.9];
    [self editCommand:app en:@"Select All" zh:@"全选"];
    [app typeText:@"draft"];
    XCUIElement *editor = app.textViews.firstMatch;
    XCTAssertEqualObjects(editor.value, @"draft");
    [address pressForDuration:0.9];
    [self editCommand:app en:@"Paste" zh:@"粘贴"];
    XCTAssertEqualObjects(editor.value, @"example.com");
    [self capture:@"Address pasted"];
    [keyboard.buttons[@"Go"] tap];
    XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:8]);
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:25]);
}

- (void)testPinyinAddress {
    XCUIApplication *app = [self openPreview];
    [self press:app named:@"Address" chinese:@"地址"];
    XCUIElement *keyboard = app.keyboards.firstMatch;
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
    XCTSkipUnless(keyboard.keys[@"数字"].exists, @"Select Simplified Chinese Pinyin before running");
    for (NSString *key in @[@"z",@"h",@"o",@"n",@"g",@"w",@"e",@"n"]) [keyboard.keys[key] tap];
    [self capture:@"Pinyin preedit"];
    XCUIElement *candidate = [app descendantsMatchingType:XCUIElementTypeAny][@"中文"].firstMatch;
    XCTAssertTrue([candidate waitForExistenceWithTimeout:4]);
    [candidate tap];
    XCTAssertEqualObjects(app.textViews.firstMatch.value, @"中文");
    [self capture:@"Pinyin committed"];
    XCTAssertTrue([self startSearch:app].exists);
}

- (void)waitForPan:(XCUIElement *)item from:(CGFloat)origin {
    NSPredicate *moved = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *element, NSDictionary *bindings) {
        return element.exists && CGRectGetMidY(element.frame) < origin - 60;
    }];
    [self expectationForPredicate:moved evaluatedWithObject:item handler:nil];
    [self waitForExpectationsWithTimeout:8 handler:nil];
}

// Gesture coordinates belong to the visible page, not the entire window.
- (void)panPage:(XCUIElement *)page start:(CGFloat)fraction travel:(CGFloat)distance {
    CGRect frame = page.frame;
    NSLog(@"History pan %@ x %.02f dx %.02f",NSStringFromCGRect(frame),fraction,distance);
    XCUICoordinate *start = [page coordinateWithNormalizedOffset:CGVectorMake(fraction,.52)];
    [start pressForDuration:.08 thenDragToCoordinate:[start coordinateWithOffset:
        CGVectorMake(frame.size.width*distance,0)] withVelocity:660 thenHoldForDuration:.15];
}

- (void)testFirstAddressDeparture {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.iana.org/domains/reserved"];
    XCUIElement *page = app.webViews.firstMatch;
    XCUIElement *marker = page.staticTexts[@"Policy-reserved domains"].firstMatch;
    XCTAssertTrue([marker waitForExistenceWithTimeout:25]);
    CGFloat before = CGRectGetMidY(marker.frame);
    XCUICoordinate *start = [page coordinateWithNormalizedOffset:CGVectorMake(.42,.76)];
    [start pressForDuration:.08 thenDragToCoordinate:[start coordinateWithOffset:CGVectorMake(0,-275)]
            withVelocity:280 thenHoldForDuration:.3];
    [self waitForPan:marker from:before];
    CGFloat scrolled = CGRectGetMidY(marker.frame);
    XCTAssertLessThan(scrolled, before-70);
    [self capture:@"First departure"];
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:25]);
    [self press:app named:@"Back" chinese:@"后退"];
    NSPredicate *restored = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *item, NSDictionary *bindings) {
        return item.exists && fabs(CGRectGetMidY(item.frame)-scrolled) < 10;
    }];
    [self expectationForPredicate:restored evaluatedWithObject:marker handler:nil];
    [self waitForExpectationsWithTimeout:18 handler:nil];
    NSLog(@"First address return %.1f -> %.1f restored %.1f",before,scrolled,CGRectGetMidY(marker.frame));
    [self capture:@"First return"];
}
- (void)testEdgeHistory {
    XCUIApplication *app = [self openPreview];
    XCUIElement *example = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCUIElement *link = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCUIElement *page = app.webViews.firstMatch;
    XCUIElement *back = [self button:app named:@"Back" chinese:@"后退"];
    XCUIElement *forward = [self button:app named:@"Forward" chinese:@"前进"];
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([example waitForExistenceWithTimeout:25]);
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    XCTAssertTrue(back.enabled);
    XCTAssertFalse(forward.enabled);
    [self capture:@"Edge origin"];
    [self panPage:page start:.015 travel:.17]; // short: cancel
    [self panPage:page start:.28 travel:.63]; // not an edge
    XCTAssertTrue(link.exists && !forward.enabled);
    [self capture:@"Edge cancelled"];
    [self panPage:page start:.015 travel:.72];
    XCTAssertTrue([example waitForExistenceWithTimeout:18]);
    XCTAssertTrue(forward.enabled);
    [self capture:@"Edge back"];
    [self panPage:page start:.985 travel:-.72];
    XCTAssertTrue([link waitForExistenceWithTimeout:18]);
    XCTAssertTrue(back.enabled && !forward.enabled);
    [self capture:@"Edge forward"];
    [link tap];
    XCUIElement *reserved = app.buttons[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([reserved waitForExistenceWithTimeout:25]);
    [self panPage:page start:.015 travel:.72];
    XCTAssertTrue([link waitForExistenceWithTimeout:18]);
    [self panPage:page start:.985 travel:-.72];
    XCTAssertTrue([reserved waitForExistenceWithTimeout:18]);
    [self capture:@"Edge same origin"];

    // A vertical drag from the same leading edge still scrolls the document.
    XCUIElement *marker = page.staticTexts[@"Policy-reserved domains"].firstMatch;
    XCTAssertTrue([marker waitForExistenceWithTimeout:8]);
    CGFloat before = CGRectGetMidY(marker.frame);
    XCUICoordinate *edge = [page coordinateWithNormalizedOffset:CGVectorMake(.015,.76)];
    [edge pressForDuration:.08 thenDragToCoordinate:[edge coordinateWithOffset:CGVectorMake(5,-275)]
           withVelocity:280 thenHoldForDuration:.3];
    [self waitForPan:marker from:before];
    CGFloat scrolled = CGRectGetMidY(marker.frame);
    XCTAssertLessThan(scrolled,before-70);
    [self capture:@"Edge scrolled"];
    [self panPage:page start:.015 travel:.72];
    XCTAssertTrue([link waitForExistenceWithTimeout:18]);
    [self panPage:page start:.985 travel:-.72];
    NSPredicate *restored = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *item, NSDictionary *bindings) {
        return item.exists && fabs(CGRectGetMidY(item.frame)-scrolled) < 10;
    }];
    [self expectationForPredicate:restored evaluatedWithObject:marker handler:nil];
    [self waitForExpectationsWithTimeout:15 handler:nil];
    NSLog(@"Edge scroll %.1f -> %.1f restored %.1f",before,scrolled,CGRectGetMidY(marker.frame));
    [self capture:@"Edge restored"];

    // Leave this reading position for another origin. The native probe
    // exercises a reload in the same event turn; here use the real toolbar.
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([example waitForExistenceWithTimeout:25]);
    [self panPage:page start:.015 travel:.72];
    [self expectationForPredicate:restored evaluatedWithObject:marker handler:nil];
    [self waitForExpectationsWithTimeout:18 handler:nil];
    CGFloat returned = CGRectGetMidY(marker.frame);
    [self press:app named:@"Reload" chinese:@"重新载入"];
    XCTAssertTrue([[self button:app named:@"Reload" chinese:@"重新载入"] waitForExistenceWithTimeout:25]);
    XCTAssertTrue([marker waitForExistenceWithTimeout:18]);
    NSLog(@"Reload marker %.1f after returning to %.1f",CGRectGetMidY(marker.frame),returned);
    [self capture:@"First reload layout"];
    [self expectationForPredicate:restored evaluatedWithObject:marker handler:nil];
    [self waitForExpectationsWithTimeout:18 handler:nil];
    NSLog(@"History reload %.1f returned %.1f reloaded %.1f",scrolled,returned,CGRectGetMidY(marker.frame));
    [self capture:@"History reload"];
}

// Capture the held portion externally with simctl: the protected card
// deliberately exposes neither a history label nor web pixels to AX.
- (void)holdPreview:(XCUIElement *)page label:(NSString *)label {
    CGRect frame = page.frame;
    XCUICoordinate *start = [page coordinateWithNormalizedOffset:CGVectorMake(.015,.54)];
    NSLog(@"Preview hold %@ %@", label, NSStringFromCGRect(frame));
    [start pressForDuration:.08 thenDragToCoordinate:[start coordinateWithOffset:
        CGVectorMake(frame.size.width*.46,0)] withVelocity:530 thenHoldForDuration:1.0];
}

- (void)testHistoryPreviewIsolation {
    XCUIApplication *app = [self openPreview];
    XCUIElement *page = app.webViews.firstMatch;
    XCUIElement *example = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCUIElement *link = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCUIElement *forward = [self button:app named:@"Forward" chinese:@"前进"];
    XCUIElement *close = [self button:app named:@"Close Private Tabs" chinese:@"关闭无痕标签页"];
    for (NSString *mode in @[@"regular", @"query", @"private"]) {
        if ([mode isEqual:@"query"]) [self press:app named:@"New Tab" chinese:@"新标签页"];
        if ([mode isEqual:@"private"]) {
            [self menu:app choose:@"Private Browsing" chinese:@"无痕浏览"];
            XCTAssertTrue([close waitForExistenceWithTimeout:10]);
        }
        [self navigate:app to:[mode isEqual:@"query"] ? @"example.com/?preview=fixture" : @"example.com"];
        XCTAssertTrue([example waitForExistenceWithTimeout:25]);
        [self navigate:app to:@"www.iana.org/help/example-domains"];
        XCTAssertTrue([link waitForExistenceWithTimeout:25]);
        CGRect original = link.frame;
        [self holdPreview:page label:mode];
        XCTAssertTrue(link.exists && !forward.enabled);
        NSPredicate *settled = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *item, NSDictionary *bindings) {
            return item.exists && fabs(item.frame.origin.x - original.origin.x) <= 1;
        }];
        [self expectationForPredicate:settled evaluatedWithObject:link handler:nil];
        [self waitForExpectationsWithTimeout:5 handler:nil];
        [self capture:[@"Settled " stringByAppendingString:mode]];
    }
    [self panPage:page start:.015 travel:.72];
    XCTAssertTrue([example waitForExistenceWithTimeout:18]);
    XCTAssertTrue(forward.enabled);
    [close tap];
    XCTAssertTrue([close waitForNonExistenceWithTimeout:8]);
    XCTAssertTrue([link waitForExistenceWithTimeout:15]);
    XCTAssertFalse(forward.enabled);
    [self capture:@"Regular restored"];
}

- (void)linkAction:(XCUIApplication *)app en:(NSString *)en zh:(NSString *)zh {
    XCUIElement *action = [[app descendantsMatchingType:XCUIElementTypeAny] matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@ AND (elementType == %d OR elementType == %d)",
         @[en,zh],XCUIElementTypeMenuItem,XCUIElementTypeButton]].firstMatch;
    XCTAssertTrue([action waitForExistenceWithTimeout:6], @"Missing link action %@", en);
    [action tap];
}

- (void)testBackgroundAudio {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"devstreaming-cdn.apple.com/videos/streaming/examples/bipbop_4x3/gear0/prog_index.m3u8"];
    XCUIElement *page = app.webViews.firstMatch;
    XCTAssertTrue([page waitForExistenceWithTimeout:25]);
    XCUIElement *transport = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Pause",@"暂停",@"Play",@"播放"]]].firstMatch;
    XCTAssertTrue([transport waitForExistenceWithTimeout:20]);
    [self addTeardownBlock:^{ [app terminate]; }];
    [self capture:@"Audio start"];
    XCUIElement *pause = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Pause",@"暂停"]]].firstMatch;
    if (!pause.exists) [transport tap];
    XCTAssertTrue([pause waitForExistenceWithTimeout:6]);
    XCUIElement *elapsed = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"value MATCHES %@", @"[0-9]+:[0-9]{2}"]].firstMatch;
    XCTAssertTrue([elapsed waitForExistenceWithTimeout:8]);
    NSInteger (^seconds)(NSString *) = ^NSInteger(NSString *clock) {
        NSArray *parts = [clock componentsSeparatedByString:@":"];
        return [parts.firstObject integerValue]*60 + [parts.lastObject integerValue];
    };
    NSInteger before = seconds(elapsed.value);
    NSLog(@"Before Home %@",elapsed.value);
    [XCUIDevice.sharedDevice pressButton:XCUIDeviceButtonHome];
    XCTAssertTrue([app waitForState:XCUIApplicationStateRunningBackground timeout:10]);
    // A background endurance window, not a delay to make the controls appear.
    // WebKit media runs out of process. Suspension of the UI process is
    // allowed; compare the player clock across a full minute of suspension.
    BOOL suspended = [app waitForState:XCUIApplicationStateRunningBackgroundSuspended timeout:45];
    NSLog(@"Host suspended %d", suspended);
    XCTAssertFalse([app waitForState:XCUIApplicationStateNotRunning timeout:65]);
    [app activate];
    XCTAssertTrue([elapsed waitForExistenceWithTimeout:8]);
    NSLog(@"After Home %@",elapsed.value);
    [self capture:@"Audio return"];
    NSInteger progress = seconds(elapsed.value) - before;
    XCTAssertGreaterThanOrEqual(progress, 60);
    XCTAssertTrue(pause.exists);
    [pause tap];
}

- (void)testHLSPlayback {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"devstreaming-cdn.apple.com/videos/streaming/examples/bipbop_4x3/bipbop_4x3_variant.m3u8"];
    XCUIElement *page = app.webViews.firstMatch;
    XCUIElement *play = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Play", @"播放", @"Play Video", @"播放视频"]]].firstMatch;
    XCUIElement *pause = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Pause",@"暂停"]]].firstMatch;
    XCTAssertTrue([page waitForExistenceWithTimeout:25]);
    XCUICoordinate *center = [page coordinateWithNormalizedOffset:CGVectorMake(.5,.5)];
    XCUIElement *transport = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Pause",@"暂停",@"Play",@"播放",@"Play Video",@"播放视频"]]].firstMatch;
    XCTAssertTrue([transport waitForExistenceWithTimeout:25]);
    if (!pause.exists) [center tap];
    XCTAssertTrue([pause waitForExistenceWithTimeout:8]);
    [self capture:@"Streaming"];
    // Apple's first segment is 9.97667 seconds. Wait for actual progress.
    XCUIElement *elapsed = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"value MATCHES %@", @"0?0:(1[1-9]|2[0-9])"]].firstMatch;
    XCTAssertTrue([elapsed waitForExistenceWithTimeout:25]);
    NSLog(@"HLS elapsed %@",elapsed.value);
    [self capture:@"Second segment"];
    // Reveal hidden controls outside the central playback targets.
    [[page coordinateWithNormalizedOffset:CGVectorMake(.28,.40)] tap];
    if (!play.exists) [center tap];
    XCTAssertTrue([play waitForExistenceWithTimeout:6]);
    [self capture:@"Paused HLS"];
}

- (void)testVideoPlayback {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"interactive-examples.mdn.mozilla.net/media/cc0-videos/flower.mp4"];
    XCUIElement *page = app.webViews.firstMatch;
    XCTAssertTrue([page waitForExistenceWithTimeout:25]);
    XCUIElement *play = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Play", @"播放", @"Play Video", @"播放视频"]]].firstMatch;
    XCTAssertTrue([play waitForExistenceWithTimeout:18]);
    [self capture:@"Player ready"];
    XCUIElement *pause = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Pause",@"暂停"]]].firstMatch;
    // WebKit reports overlapping seek and play button frames. Use the visible video center.
    XCUICoordinate *center = [page coordinateWithNormalizedOffset:CGVectorMake(.5,.5)];
    [center tap];
    XCTAssertTrue([pause waitForExistenceWithTimeout:3]);
    XCUIElement *elapsed = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"value IN %@", @[@"0:01",@"00:01",@"0:02",@"00:02"]]].firstMatch;
    XCTAssertTrue([elapsed waitForExistenceWithTimeout:3]);
    NSLog(@"Playback time %@",elapsed.value);
    [self capture:@"Player running"];
    [center tap];
    XCTAssertTrue([play waitForExistenceWithTimeout:4]);
    XCUIElement *expand = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Enter Full Screen",@"Enter Fullscreen",@"进入全屏幕"]]].firstMatch;
    XCTAssertTrue([expand waitForExistenceWithTimeout:8]);
    [expand tap];
    // WebKit may keep the inline view in the accessibility tree while AVKit is presenting.
    XCUIElement *done = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Done",@"Close",@"Exit Full Screen",@"完成",@"关闭",@"退出全屏幕"]]].firstMatch;
    XCUIElement *movie = app.otherElements[@"Media"].firstMatch;
    CGFloat width = app.frame.size.width;
    NSPredicate *wide = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *item, NSDictionary *bindings) {
        return item.exists && fabs(item.frame.size.width - width) <= 1;
    }];
    [self expectationForPredicate:wide evaluatedWithObject:movie handler:nil];
    [self waitForExpectationsWithTimeout:8 handler:nil];
    NSLog(@"Movie covers %.1f pt; inline %.1f pt", movie.frame.size.width, page.frame.size.width);
    [self capture:@"Full movie"];
    if (!done.exists) [[app coordinateWithNormalizedOffset:CGVectorMake(.5,.5)] tap];
    XCTAssertTrue([done waitForExistenceWithTimeout:5]);
    [self capture:@"Full controls"];
    [done tap];
    XCTAssertTrue([expand waitForExistenceWithTimeout:8]);
    XCTAssertTrue([movie waitForNonExistenceWithTimeout:6]);
    XCTAssertTrue([[self button:app named:@"Address" chinese:@"地址"] waitForExistenceWithTimeout:6]);
    XCTAssertLessThan(page.frame.size.width,width);
    [self capture:@"Inline return"];
}

- (void)testPictureInPicture {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"interactive-examples.mdn.mozilla.net/media/cc0-videos/flower.mp4"];
    XCUIElement *pip = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Enter Picture in Picture",@"进入“画中画”"]]].firstMatch;
    XCTAssertTrue([pip waitForExistenceWithTimeout:18]);
    [pip tap];
    XCUIApplication *system = [[XCUIApplication alloc] initWithBundleIdentifier:@"com.apple.springboard"];
    XCUIElement *end = [system.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Exit Picture in Picture",@"Restore Full Screen",@"Return to App",@"返回App",@"恢复全屏幕",@"退出“画中画”"]]].firstMatch;
    XCTAssertTrue([end waitForExistenceWithTimeout:5]);
    XCUIElement *playing = [system.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Pause", @"暂停"]]].firstMatch;
    XCTAssertTrue([playing waitForExistenceWithTimeout:3]);
    [self capture:@"Picture in Picture"];
    // This five-second clip may already end between querying Pause and tapping it.
    // Wait for the system player to finish, then use its return action.
    XCUIElement *paused = [system.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Play", @"播放"]]].firstMatch;
    XCTAssertTrue([paused waitForExistenceWithTimeout:8]);
    [end tap];
    // Check for the restored player at the destination. The system UI
    // process can keep an old PiP control in the accessibility hierarchy.
    XCTAssertTrue([pip waitForExistenceWithTimeout:8]);
    XCTAssertTrue(pip.hittable);
    [self capture:@"Picture return"];
}

- (void)testRelatedPopup {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.selenium.dev/selenium/web/javascriptPage.html"];
    XCUIElement *link = app.webViews.links[@"Click me to open a new window"].firstMatch;
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    [self menu:app choose:@"Site Settings" chinese:@"网站设置"];
    [self capture:@"Popup choice"];
    if (NSProcessInfo.processInfo.operatingSystemVersion.majorVersion < 27) {
        XCTAssertTrue([[self button:app named:@"Request Desktop Site" chinese:@"请求桌面网站"] waitForExistenceWithTimeout:6]);
        XCTAssertFalse([self button:app named:@"Allow One Same-Site Pop-Up (20s)" chinese:@"允许一次同站弹窗（20 秒）"].exists);
        [self press:app named:@"Cancel" chinese:@"取消"];
        return;
    }
    [self linkAction:app en:@"Allow One Same-Site Pop-Up (20s)" zh:@"允许一次同站弹窗（20 秒）"];
    [link tap];
    XCUIElement *close = app.webViews.links[@"this"].firstMatch;
    XCTAssertTrue([close waitForExistenceWithTimeout:12]);
    [self capture:@"Related window"];
    // The link can report non-hittable while the form sheet is presenting.
    CGRect target = close.frame;
    [[[app coordinateWithNormalizedOffset:CGVectorMake(0,0)]
        coordinateWithOffset:CGVectorMake(CGRectGetMidX(target), CGRectGetMidY(target))] tap];
    XCTAssertTrue([close waitForNonExistenceWithTimeout:5]);
    XCTAssertTrue([link waitForExistenceWithTimeout:6]);
    [self capture:@"Opener return"];
    [link tap];
    XCTAssertFalse([close waitForExistenceWithTimeout:4]);
    XCTAssertTrue(link.exists);
    [self menu:app choose:@"Site Settings" chinese:@"网站设置"];
    [self linkAction:app en:@"Allow One Same-Site Pop-Up (20s)" zh:@"允许一次同站弹窗（20 秒）"];
    [link tap];
    XCTAssertTrue([close waitForExistenceWithTimeout:12]);
    XCUIElement *bar = app.navigationBars[@"www.selenium.dev"].firstMatch;
    XCTAssertTrue([bar waitForExistenceWithTimeout:6]);
    [bar.buttons.firstMatch tap];
    XCTAssertTrue([close waitForNonExistenceWithTimeout:6]);
    XCTAssertTrue([link waitForExistenceWithTimeout:6]);
    [self capture:@"Native close"];
}

- (void)testSiteDisplay {
    XCUIApplication *app = [self openPreview];
    XCUIElement *desktop = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label CONTAINS 'Macintosh'"]].firstMatch;
    XCUIElement *mobile = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label CONTAINS 'iPad' OR label CONTAINS 'Mobile/'"]].firstMatch;
    [self navigate:app to:@"httpbingo.org/user-agent?source=agc-display"];
    XCTAssertTrue([desktop waitForExistenceWithTimeout:25]);
    [self capture:@"System site"];
    [self menu:app choose:@"Site Settings" chinese:@"网站设置"];
    [self capture:@"Site choices"];
    [self linkAction:app en:@"Request Mobile Site" zh:@"请求移动网站"];
    XCTAssertTrue([mobile waitForExistenceWithTimeout:20]);
    XCTAssertFalse(desktop.exists);
    [self capture:@"Mobile site"];
    [app terminate];
    [app launch];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:15]);
    [self navigate:app to:@"httpbingo.org/user-agent?source=agc-relaunch"];
    XCTAssertTrue([mobile waitForExistenceWithTimeout:25]);
    XCTAssertFalse(desktop.exists);
    [self capture:@"Mobile after restart"];
    [self menu:app choose:@"Private Browsing" chinese:@"无痕浏览"];
    XCUIElement *close = [self button:app named:@"Close Private Tabs" chinese:@"关闭无痕标签页"];
    XCTAssertTrue([close waitForExistenceWithTimeout:10]);
    [self navigate:app to:@"httpbingo.org/user-agent?source=agc-private"];
    XCTAssertTrue([desktop waitForExistenceWithTimeout:20]);
    XCTAssertFalse(mobile.exists);
    [self capture:@"Private default site"];
    [close tap];
    XCTAssertTrue([mobile waitForExistenceWithTimeout:10]);
    [self press:app named:@"New Tab" chinese:@"新标签页"];
    [self navigate:app to:@"httpbingo.org/user-agent?source=agc-repeat"];
    XCTAssertTrue([mobile waitForExistenceWithTimeout:20]);
    [self menu:app choose:@"Site Settings" chinese:@"网站设置"];
    [self capture:@"Remembered mode"];
    [self linkAction:app en:@"Request Desktop Site" zh:@"请求桌面网站"];
    XCTAssertTrue([desktop waitForExistenceWithTimeout:20]);
    XCTAssertFalse(mobile.exists);
    [self capture:@"Desktop site"];
    [self menu:app choose:@"Site Settings" chinese:@"网站设置"];
    [self linkAction:app en:@"System Default" zh:@"跟随系统"];
    XCTAssertTrue([desktop waitForExistenceWithTimeout:20]);
}

- (void)testServerRedirect {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"iana.org/help/example-domains"];
    XCUIElement *link = app.webViews.links[@"Public Technical Identifiers"].firstMatch;
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    [self capture:@"Canonical host"];
    [link tap];
    XCTAssertTrue([[self button:app named:@"Open Link" chinese:@"打开链接"] waitForExistenceWithTimeout:8]);
    XCTAssertTrue(link.exists);
}

- (void)testDirectLinkPair {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCUIElement *link = app.webViews.links[@"Public Technical Identifiers"].firstMatch;
    XCUIElement *offer = [self button:app named:@"Open Link" chinese:@"打开链接"];
    XCUIElement *target = app.buttons[@"Public Technical Identifiers (PTI)"].firstMatch;
    for (int i = 0; i < 2; i++) {
        XCTAssertTrue([link waitForExistenceWithTimeout:25]);
        [link tap];
        if (!i) {
            XCTAssertTrue([offer waitForExistenceWithTimeout:8]);
            [offer tap];
            [self capture:@"Link pair"];
            [self linkAction:app en:@"Open Links Directly in This Tab" zh:@"在此标签页直接打开链接"];
        }
        XCTAssertTrue([target waitForExistenceWithTimeout:25]);
        XCTAssertFalse(offer.exists);
        [self press:app named:@"Back" chinese:@"后退"];
    }
    XCTAssertTrue([link waitForExistenceWithTimeout:20]);
    [XCUIDevice.sharedDevice pressButton:XCUIDeviceButtonHome];
    XCTAssertTrue([app waitForState:XCUIApplicationStateRunningBackground timeout:10]);
    [app activate];
    XCTAssertTrue([link waitForExistenceWithTimeout:10]);
    [link tap];
    XCTAssertTrue([offer waitForExistenceWithTimeout:8]);
    XCTAssertTrue(link.exists);
    [self capture:@"Review restored"];
}

- (void)testReviewedLinks {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCUIElement *link = app.webViews.links[@"Public Technical Identifiers"].firstMatch;
    XCUIElement *offer = [self button:app named:@"Open Link" chinese:@"打开链接"];
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    [link tap];
    XCTAssertTrue([offer waitForExistenceWithTimeout:8]);
    XCTAssertTrue(link.exists && !app.keyboards.firstMatch.exists);
    [offer tap];
    [self capture:@"Cross site choices"];
    [self linkAction:app en:@"Open in Background" zh:@"在后台打开"];
    XCUIElement *other = app.buttons[@"Public Technical Identifiers (PTI)"].firstMatch;
    XCTAssertTrue([other waitForExistenceWithTimeout:25]);
    XCTAssertTrue(link.exists && !offer.exists);
    [self capture:@"Background destination"];
    [link tap];
    XCTAssertTrue([offer waitForExistenceWithTimeout:8]);
    [offer tap];
    [self linkAction:app en:@"Open" zh:@"打开"];
    XCTAssertTrue([link waitForNonExistenceWithTimeout:20]);
    XCTAssertTrue([app.webViews.firstMatch waitForExistenceWithTimeout:10]);
    [self capture:@"Cross site open"];
    [self press:app named:@"Back" chinese:@"后退"];
    XCTAssertTrue([link waitForExistenceWithTimeout:18]);
}

- (void)testReviewedWindow {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.selenium.dev/selenium/web/xhtmlTest.html"];
    XCUIElement *link = app.webViews.links[@"Create a new anonymous window"].firstMatch;
    XCUIElement *offer = [self button:app named:@"Open Link" chinese:@"打开链接"];
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    [link tap];
    XCTAssertTrue([offer waitForExistenceWithTimeout:8]);
    XCTAssertTrue(link.exists && !app.keyboards.firstMatch.exists);
    [offer tap];
    [self capture:@"New window choices"];
    [self linkAction:app en:@"Open in New Tab" zh:@"在新标签页中打开"];
    XCTAssertTrue([app.buttons[@"This page has iframes"].firstMatch waitForExistenceWithTimeout:25]);
    XCTAssertTrue(app.buttons[@"XHTML Test Page"].firstMatch.exists);
    [self capture:@"Independent new tab"];
    [app.buttons[@"XHTML Test Page"].firstMatch tap];
    XCTAssertTrue([link waitForExistenceWithTimeout:10]);
    XCTAssertFalse(offer.exists);
}

- (void)testImageActions {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"httpbingo.org/image/png"];
    XCUIElement *image = app.webViews.images.firstMatch;
    XCTAssertTrue([image waitForExistenceWithTimeout:25]);
    [self capture:@"Web image"];
    [[image coordinateWithNormalizedOffset:CGVectorMake(.5,.5)] pressForDuration:1.1];
    [self capture:@"Native image menu"];
    XCUIElement *copy = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN {'Copy','拷贝','复制','Copy Image','拷贝图像','复制图像'}"]].firstMatch;
    XCTAssertTrue([copy waitForExistenceWithTimeout:8]);
    [copy tap];
    XCTAssertTrue([copy waitForNonExistenceWithTimeout:8]);
    XCTAssertTrue(image.exists);
}

- (void)testTextDrop {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCUIElement *heading = app.webViews.staticTexts[@"Example Domains"].firstMatch;
    XCTAssertTrue([heading waitForExistenceWithTimeout:25]);
    XCUICoordinate *word = [heading coordinateWithNormalizedOffset:CGVectorMake(.2,.5)];
    [word pressForDuration:1.0];
    XCUIElement *copy = [app.menuItems matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Copy",@"复制"]]].firstMatch;
    XCTAssertTrue([copy waitForExistenceWithTimeout:6]);
    [self capture:@"Selected text"];
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    [word pressForDuration:0.65 thenDragToCoordinate:[address coordinateWithNormalizedOffset:CGVectorMake(.5,.5)]
        withVelocity:300 thenHoldForDuration:0.55];
    [self capture:@"Text dropped"];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:10]);
    XCTAssertEqualObjects(app.textViews.firstMatch.value, @"Example");
}
#if AGC_TEST_LOCAL_FILE_DROP
// Disposable simulator only. Verify the public 14-byte fixture with check-ipad-files.sh before and after.
// Arrange Files over the browser with On My iPad visible and the browser address button uncovered.
- (void)testLocalTextDrop {
    XCUIApplication *app = [self openPreview];
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    CGRect target = address.frame;
    XCUIApplication *files = [[XCUIApplication alloc] initWithBundleIdentifier:@"com.apple.DocumentsApp"];
    [files activate];
    @try {
        XCUIElement *sample = files.cells[@"Download, txt"].firstMatch;
        XCTAssertTrue([sample waitForExistenceWithTimeout:10]);
        XCTAssertTrue([sample.label hasSuffix:@", 14 字节"] || [sample.label hasSuffix:@", 14 bytes"]);
        CGRect frame = files.windows.firstMatch.frame;
        XCTAssertFalse(CGRectContainsPoint(frame, CGPointMake(CGRectGetMidX(target), CGRectGetMidY(target))));
        XCTAssertTrue(sample.hittable && address.hittable);
        [sample pressForDuration:.65 thenDragToElement:address withVelocity:400 thenHoldForDuration:.75];
        [app activate];
        [self expectationForPredicate:[NSPredicate predicateWithFormat:@"value == %@", @"Hello, World!"]
                   evaluatedWithObject:app.textViews.firstMatch handler:nil];
        [self waitForExpectationsWithTimeout:10 handler:nil];
        XCTAssertFalse(app.webViews.staticTexts.firstMatch.exists);
        [self capture:@"Local file draft"];
    } @finally {
        [files terminate];
        [app activate];
    }
}
#endif
- (void)testAddressDrop {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCUIElement *link = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    [link pressForDuration:0.6 thenDragToElement:address withVelocity:350 thenHoldForDuration:0.6];
    [self capture:@"Link dropped"];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:10]);
    XCTAssertTrue([app.textViews.firstMatch.value hasPrefix:@"https://www.iana.org/domains/reserved"]);
    XCTAssertFalse(app.buttons[@"IANA-managed Reserved Domains"].firstMatch.exists);
    [self capture:@"Drop review"];
    [app.keyboards.firstMatch.buttons[@"Go"] tap];
    XCTAssertTrue([app.buttons[@"IANA-managed Reserved Domains"].firstMatch waitForExistenceWithTimeout:20]);
    XCTAssertTrue(app.buttons[@"Example Domains"].firstMatch.exists);
}
- (void)testLinkHoldActions {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCUIElement *link = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCUIElement *other = app.buttons[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    [link pressForDuration:1.0];
    [self capture:@"Hold menu"];
    XCTAssertFalse(other.exists);
    [self linkAction:app en:@"Open in Background" zh:@"在后台打开"];
    XCTAssertTrue([other waitForExistenceWithTimeout:20]);
    XCTAssertTrue(link.exists && !app.keyboards.firstMatch.exists);
    [self capture:@"Hold background"];
    XCUIElement *cross = app.webViews.links[@"Public Technical Identifiers"].firstMatch;
    [cross pressForDuration:1.0];
    [self capture:@"Hold cross site"];
    [self linkAction:app en:@"Open in New Tab" zh:@"在新标签页中打开"];
    XCTAssertTrue([app.buttons[@"Public Technical Identifiers (PTI)"].firstMatch waitForExistenceWithTimeout:25]);
    XCTAssertTrue(other.exists && app.buttons[@"Example Domains"].firstMatch.exists);
    XCTAssertFalse(cross.exists);
    [self capture:@"Hold foreground"];
}

- (void)testPageGestures {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCUIElement *link = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    [link pressForDuration:1.0];
    [self capture:@"Link hold"];
    [[app coordinateWithNormalizedOffset:CGVectorMake(.88,.18)] tap];
    XCTAssertTrue(app.buttons[@"Example Domains"].firstMatch.exists);
    XCUIElement *page = app.webViews.firstMatch;
    XCUIElement *heading = page.staticTexts[@"Example Domains"].firstMatch;
    [heading pressForDuration:1.0];
    XCUIElement *copy = [app.menuItems matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Copy",@"复制"]]].firstMatch;
    XCTAssertTrue([copy waitForExistenceWithTimeout:6]);
    [self capture:@"Text selection"];
    [copy tap];
    [link tap];
    XCUIElement *target = app.buttons[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([target waitForExistenceWithTimeout:25]);
    [self press:app named:@"Back" chinese:@"后退"];
    XCTAssertTrue([link waitForExistenceWithTimeout:15]);
    [self press:app named:@"Forward" chinese:@"前进"];
    XCTAssertTrue([target waitForExistenceWithTimeout:15]);
    [self press:app named:@"Back" chinese:@"后退"];
    XCTAssertTrue([heading waitForExistenceWithTimeout:15]);
    CGFloat original = heading.frame.size.height;
    [page pinchWithScale:3 velocity:2];
    NSPredicate *zoomed = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *text, NSDictionary *bindings) {
        return text.exists && text.frame.size.height > original * 1.2;
    }];
    [self expectationForPredicate:zoomed evaluatedWithObject:heading handler:nil];
    [self waitForExpectationsWithTimeout:6 handler:nil];
    [self capture:@"Pinch zoom"];
    XCTAssertGreaterThan(heading.frame.size.height, original * 1.2);
    // With a forward item, a trailing-edge swipe on the magnified page
    // must pan the content instead of advancing through history.
    CGFloat x = CGRectGetMinX(heading.frame);
    [self panPage:page start:.985 travel:-.72];
    XCTAssertTrue(heading.exists && link.exists);
    NSLog(@"Zoom pan %.1f -> %.1f",x,CGRectGetMinX(heading.frame));
    XCTAssertLessThan(CGRectGetMinX(heading.frame),x-50);
    XCTAssertTrue([self button:app named:@"Forward" chinese:@"前进"].enabled);
    [self capture:@"Edge zoom pan"];
}

- (void)testSavePDF {
    XCUIApplication *app = [self openPreview];
    NSString *url = [@"www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf?visit="
        stringByAppendingString:NSUUID.UUID.UUIDString];
    [self navigate:app to:url];
    XCTAssertTrue([app.staticTexts[@"dummy.pdf"].firstMatch waitForExistenceWithTimeout:25]);
    [self menu:app choose:@"Save PDF" chinese:@"存储 PDF"];
    XCUIElement *save = [self button:app named:@"Save" chinese:@"保存"];
    XCTAssertTrue([save waitForExistenceWithTimeout:25]);
    [self capture:@"PDF Files"];
    [self press:app named:@"Cancel" chinese:@"取消"];
    XCTAssertTrue([save waitForNonExistenceWithTimeout:10]);
    XCTAssertTrue(app.staticTexts[@"dummy.pdf"].firstMatch.exists);
}

- (void)testReadPDF {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf"];
    XCUIElement *pdf = [[app descendantsMatchingType:XCUIElementTypeAny] matchingPredicate:
        [NSPredicate predicateWithFormat:@"label CONTAINS[c] 'dummy' OR label CONTAINS 'PDF'"]].firstMatch;
    XCTAssertTrue([pdf waitForExistenceWithTimeout:25]);
    [self capture:@"PDF document"];
    [self press:app named:@"Find in page" chinese:@"在页面中查找"];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:8]);
    [app typeText:@"dummy"];
    XCTAssertTrue([app.staticTexts[@"1 / 1"].firstMatch waitForExistenceWithTimeout:10]);
    [self capture:@"PDF search"];
    [self press:app named:@"Close Find" chinese:@"关闭查找"];
}

- (void)testFindInPage {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCUIElement *link = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    [self press:app named:@"Find in page" chinese:@"在页面中查找"];
    XCUIElement *keyboard = app.keyboards.firstMatch;
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:8]);
    [app typeText:@"domain"];
    XCUIElement *first = [app.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label MATCHES '1 / [0-9]+'"]].firstMatch;
    XCTAssertTrue([first waitForExistenceWithTimeout:10]);
    NSString *count = [first.label componentsSeparatedByString:@" / "].lastObject;
    XCTAssertGreaterThan(count.integerValue, 1);
    [self capture:@"First match"];
    [self press:app named:@"Next Match" chinese:@"下一个匹配项"];
    XCTAssertTrue([app.staticTexts[[@"2 / " stringByAppendingString:count]].firstMatch waitForExistenceWithTimeout:8]);
    [self capture:@"Next match"];
    [self press:app named:@"Previous Match" chinese:@"上一个匹配项"];
    XCTAssertTrue([first waitForExistenceWithTimeout:8]);
    [self press:app named:@"Close Find" chinese:@"关闭查找"];
    XCTAssertTrue([first waitForNonExistenceWithTimeout:6]);
    XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:6]);
    XCTAssertTrue(link.exists);
    [self capture:@"Find closed"];
}

- (void)testTabReorder {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *first = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([first waitForExistenceWithTimeout:25]);
    [self press:app named:@"New Tab" chinese:@"新标签页"];
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCUIElement *last = app.buttons[@"Example Domains"].firstMatch;
    XCTAssertTrue([last waitForExistenceWithTimeout:25]);
    XCUIElement *doc = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([doc waitForExistenceWithTimeout:25]);
    CGRect a = first.frame, b = last.frame;
    XCTAssertLessThan(CGRectGetMidY(a), CGRectGetMidY(b));
    NSLog(@"Rows before %@ / %@", NSStringFromCGRect(a), NSStringFromCGRect(b));
    [self capture:@"Tabs before"];
    // The grip is inset at the trailing edge, not the row's title.
    XCUICoordinate *grip = [first coordinateWithNormalizedOffset:CGVectorMake(.86,.5)];
    [grip pressForDuration:0.12 thenDragToCoordinate:
        [last coordinateWithNormalizedOffset:CGVectorMake(.86,.8)]];
    [self capture:@"Tabs moved"];
    NSLog(@"Rows after %@ / %@", NSStringFromCGRect(first.frame), NSStringFromCGRect(last.frame));
    XCTAssertEqualWithAccuracy(CGRectGetMinY(first.frame), CGRectGetMinY(b), 1);
    XCTAssertEqualWithAccuracy(CGRectGetMinY(last.frame), CGRectGetMinY(a), 1);
    XCTAssertTrue(doc.exists);
    [[first coordinateWithNormalizedOffset:CGVectorMake(.86,.5)] pressForDuration:0.12 thenDragToCoordinate:
        [last coordinateWithNormalizedOffset:CGVectorMake(.86,.2)]];
    [self capture:@"Tabs returned"];
    XCTAssertEqualWithAccuracy(CGRectGetMinY(first.frame), CGRectGetMinY(a), 1);
    XCTAssertEqualWithAccuracy(CGRectGetMinY(last.frame), CGRectGetMinY(b), 1);
    XCTAssertTrue(doc.exists);
    [first tap];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:8]);
    XCTAssertFalse(doc.exists);
    [self capture:@"First tab selected"];
}
- (void)savePair:(XCUIApplication *)app action:(NSString *)name chinese:(NSString *)zh {
    NSArray *sites = @[@"example.com", @"www.iana.org/help/example-domains"];
    NSArray *titles = @[@"Example Domain", @"Example Domains"];
    for (NSString *title in titles) XCTAssertFalse(app.buttons[title].firstMatch.exists);
    for (NSUInteger i = 0; i < sites.count; ++i) {
        if (i) [self press:app named:@"New Tab" chinese:@"新标签页"];
        [self navigate:app to:sites[i]];
        XCUIElement *tab = app.buttons[titles[i]].firstMatch;
        XCTAssertTrue([tab waitForExistenceWithTimeout:25]);
        if (i || ![name isEqualToString:@"Add to Favorites"]) [tab pressForDuration:1.0];
        [self press:app named:name chinese:zh];
    }
    [self backgroundAndRelaunch:app];
    for (NSString *title in titles) XCTAssertTrue([app.buttons[title].firstMatch waitForExistenceWithTimeout:12]);
}
- (void)removePair:(XCUIApplication *)app action:(NSString *)name chinese:(NSString *)zh {
    for (NSString *title in @[@"Example Domain", @"Example Domains"]) {
        XCUIElement *item = app.buttons[title].firstMatch;
        [item pressForDuration:1.0];
        [self press:app named:name chinese:zh];
        XCTAssertTrue([item waitForNonExistenceWithTimeout:8]);
    }
}
- (XCUIElement *)renameNewFolder:(XCUIApplication *)app to:(NSString *)name {
    XCUIElement *folder = [self button:app named:@"New Folder" chinese:@"新建文件夹"];
    XCTAssertTrue([folder waitForExistenceWithTimeout:8]);
    [folder pressForDuration:1.0];
    [self press:app named:@"Rename Folder" chinese:@"重命名文件夹"];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:6]);
    [self capture:@"Folder editor"];
    [app typeText:name];
    [app typeText:@"\n"];
    XCUIElement *renamed = app.buttons[name].firstMatch;
    XCTAssertTrue([renamed waitForExistenceWithTimeout:8]);
    XCTAssertTrue([app.keyboards.firstMatch waitForNonExistenceWithTimeout:6]);
    return renamed;
}

- (void)testSettingsRetentionCancel {
    XCUIApplication *app = [self openPreview];
    [self menu:app choose:@"Settings" chinese:@"设置"];
    XCUIElement *keep = [app.switches matchingPredicate:[NSPredicate predicateWithFormat:
        @"label IN {'Keep website data','保留网站数据'}"]].firstMatch;
    XCTAssertTrue([keep waitForExistenceWithTimeout:8]);
    XCTAssertFalse([keep.value boolValue]);
    [[keep coordinateWithNormalizedOffset:CGVectorMake(.91,.5)] tap];
    XCUIElement *cancel = [self button:app named:@"Cancel" chinese:@"取消"];
    XCTAssertTrue([cancel waitForExistenceWithTimeout:8]);
    [self capture:@"Retention confirmation"];
    [cancel tap];
    XCTAssertTrue([cancel waitForNonExistenceWithTimeout:8]);
    [self menu:app choose:@"Settings" chinese:@"设置"];
    XCTAssertTrue([keep waitForExistenceWithTimeout:8]);
    XCTAssertFalse([keep.value boolValue]);
    [self press:app named:@"Done" chinese:@"完成"];
}
- (void)testSharedGeneralSettings {
    XCUIApplication *app = [self openPreview];
    [self menu:app choose:@"Settings" chinese:@"设置"];
    XCUIElement *engine = [self button:app named:@"Search Engine" chinese:@"搜索引擎"];
    XCTAssertTrue([engine waitForExistenceWithTimeout:10]);
    XCTAssertTrue([[self button:app named:@"Language" chinese:@"语言"] exists]);
    XCTAssertTrue([[self button:app named:@"Unload inactive tabs after" chinese:@"闲置标签页卸载时间"] exists]);
    [self capture:@"General Settings"];
    NSString *original = engine.value;
    XCTAssertTrue(original.length > 0);
    NSString *other = [original isEqual:@"Bing"] ? @"Google" : @"Bing";
    for (NSString *target in @[other, original]) {
        [engine tap];
        XCUIElement *item = [[app descendantsMatchingType:XCUIElementTypeAny] matchingPredicate:
            [NSPredicate predicateWithFormat:@"label == %@",target]].firstMatch;
        XCTAssertTrue([item waitForExistenceWithTimeout:6]);
        [item tap];
        [self expectationForPredicate:[NSPredicate predicateWithFormat:@"value == %@",target] evaluatedWithObject:engine handler:nil];
        [self waitForExpectationsWithTimeout:8 handler:nil];
        [self press:app named:@"Done" chinese:@"完成"];
        XCTAssertTrue([engine waitForNonExistenceWithTimeout:8]);
        if ([target isEqual:other]) {
            [app terminate];
            app = [self openPreview];
            [self menu:app choose:@"Settings" chinese:@"设置"];
            engine = [self button:app named:@"Search Engine" chinese:@"搜索引擎"];
            XCTAssertTrue([engine waitForExistenceWithTimeout:10]);
            XCTAssertEqualObjects(engine.value,other);
        }
    }
}
- (void)testSharedFolderDraft {
    XCUIApplication *app = [self openPreview];
    [self menu:app choose:@"New Folder" chinese:@"新建文件夹"];
    XCUIElement *folder = [self renameNewFolder:app to:@"DraftFolder"];
    [folder pressForDuration:1.0];
    [self press:app named:@"Add Tab to Folder" chinese:@"把标签页添加到文件夹"];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:8]);
    XCTAssertEqual(app.webViews.count, 0);
    [app typeText:@"example.com"];
    [self submitAddress:app.keyboards.firstMatch];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [self capture:@"Folder destination"];
    [folder pressForDuration:1.0];
    [self press:app named:@"Delete Folder" chinese:@"删除文件夹"];
    XCUIElement *alert = app.alerts.firstMatch;
    XCTAssertTrue([alert waitForExistenceWithTimeout:6]);
    XCTAssertTrue([alert.label containsString:@"DraftFolder"]);
    [[alert.buttons matchingPredicate:[NSPredicate predicateWithFormat:@"label IN %@",@[@"Delete Folder",@"删除文件夹"]]].firstMatch tap];
    XCTAssertTrue([folder waitForNonExistenceWithTimeout:8]);
    XCTAssertTrue([body waitForNonExistenceWithTimeout:8]);
}
- (void)testNestedFolders {
    XCUIApplication *app = [self openPreview];
    XCUIElement *fresh = [self button:app named:@"New Folder" chinese:@"新建文件夹"];
    XCTAssertFalse(fresh.exists || app.buttons[@"Books"].exists || app.buttons[@"Reading"].exists,
                   @"Use an empty saved-items catalog");
    [self menu:app choose:@"New Folder" chinese:@"新建文件夹"];
    XCUIElement *parent = [self renameNewFolder:app to:@"Books"];
    [parent pressForDuration:1.0];
    [self press:app named:@"New Folder Inside" chinese:@"在其中新建文件夹"];
    XCUIElement *child = [self renameNewFolder:app to:@"Reading"];
    XCTAssertEqualWithAccuracy(CGRectGetMidY(child.frame)-CGRectGetMidY(parent.frame),46,1);
    [self capture:@"Nested open"];
    [parent tap];
    XCTAssertTrue([child waitForNonExistenceWithTimeout:5]);
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([parent waitForExistenceWithTimeout:12]);
    XCTAssertFalse(child.exists || fresh.exists);
    [self capture:@"Nested closed"];
    [parent tap];
    XCTAssertTrue([child waitForExistenceWithTimeout:6]);
    [child pressForDuration:1.0];
    [self press:app named:@"Delete Folder" chinese:@"删除文件夹"];
    XCTAssertTrue([child waitForNonExistenceWithTimeout:6]);
    [parent pressForDuration:1.0];
    [self press:app named:@"Delete Folder" chinese:@"删除文件夹"];
    XCTAssertTrue([parent waitForNonExistenceWithTimeout:6]);
}

- (void)dragGrip:(XCUIElement *)source atX:(CGFloat)x to:(XCUIElement *)target offset:(CGFloat)dy {
    CGRect row = source.frame;
    CGFloat y = CGRectGetMidY(target.frame) + dy;
    NSLog(@"Grip %@ -> %@ offset %.0f",NSStringFromCGRect(row),NSStringFromCGRect(target.frame),dy);
    XCUICoordinate *grip = [[source coordinateWithNormalizedOffset:CGVectorMake(0,.5)]
                            coordinateWithOffset:CGVectorMake(x-CGRectGetMinX(row),0)];
    [grip pressForDuration:.12 thenDragToCoordinate:[grip coordinateWithOffset:CGVectorMake(0,y-CGRectGetMidY(row))]];
}

- (void)testFolderMoves {
    XCUIApplication *app = [self openPreview];
    XCUIElement *pin = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertFalse(pin.exists || app.buttons[@"Books"].exists || app.buttons[@"Reading"].exists,
                   @"Use an empty saved-items catalog");
    [self menu:app choose:@"New Folder" chinese:@"新建文件夹"];
    XCUIElement *books = [self renameNewFolder:app to:@"Books"];
    [self menu:app choose:@"New Folder" chinese:@"新建文件夹"];
    XCUIElement *reading = [self renameNewFolder:app to:@"Reading"];
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([pin waitForExistenceWithTimeout:25]);
    [pin pressForDuration:1.0];
    [self press:app named:@"Pin to Space" chinese:@"固定到空间"];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([pin waitForExistenceWithTimeout:12]);
    CGFloat x = CGRectGetMaxX(pin.frame)-22;
    [self dragGrip:pin atX:x to:reading offset:0];
    [reading tap];
    XCTAssertTrue([pin waitForNonExistenceWithTimeout:6]);
    [books tap]; // a closed, empty destination
    [self dragGrip:reading atX:x to:books offset:0];
    [self capture:@"Moved branch"];
    XCTAssertTrue(reading.exists);
    XCTAssertFalse(pin.exists);
    [books tap];
    XCTAssertTrue([reading waitForNonExistenceWithTimeout:6]);
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([books waitForExistenceWithTimeout:12]);
    XCTAssertFalse(reading.exists || pin.exists);
    [books tap];
    XCTAssertTrue([reading waitForExistenceWithTimeout:6]);
    XCTAssertFalse(pin.exists);
    [reading tap];
    XCTAssertTrue([pin waitForExistenceWithTimeout:6]);
    [pin tap];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [self capture:@"Nested website"];
    [self dragGrip:books atX:x to:reading offset:0]; // invalid parent cycle
    XCTAssertTrue(books.exists && reading.exists && pin.exists);
    [self dragGrip:pin atX:x to:books offset:0];
    [reading tap];
    XCTAssertTrue(pin.exists && body.exists);
    [self capture:@"Parent website"];
    [self dragGrip:pin atX:x to:books offset:-17];
    XCTAssertLessThan(CGRectGetMidY(pin.frame),CGRectGetMidY(books.frame));
    [books tap];
    XCTAssertTrue([reading waitForNonExistenceWithTimeout:6]);
    XCTAssertTrue(pin.exists && body.exists);
    [self capture:@"Root website"];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([pin waitForExistenceWithTimeout:12]);
    XCTAssertFalse(reading.exists);
    [books tap];
    XCTAssertTrue([reading waitForExistenceWithTimeout:6]);
    [self dragGrip:reading atX:x to:books offset:-17];
    [books tap];
    XCTAssertTrue(reading.exists);
    XCTAssertLessThan(CGRectGetMidY(reading.frame),CGRectGetMidY(books.frame));
    [self capture:@"Root folders"];
    [pin pressForDuration:1.0];
    [self press:app named:@"Remove Pin" chinese:@"取消固定"];
    XCTAssertTrue([pin waitForNonExistenceWithTimeout:6]);
    for (XCUIElement *folder in @[reading,books]) {
        [folder pressForDuration:1.0];
        [self press:app named:@"Delete Folder" chinese:@"删除文件夹"];
        XCTAssertTrue([folder waitForNonExistenceWithTimeout:6]);
    }
}

- (void)testFolderDelete {
    XCUIApplication *app = [self openPreview];
    XCUIElement *pin = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertFalse(pin.exists || app.buttons[@"Books"].exists || app.buttons[@"Reading"].exists,
                   @"Use an empty saved-items catalog");
    [self menu:app choose:@"New Folder" chinese:@"新建文件夹"];
    XCUIElement *books = [self renameNewFolder:app to:@"Books"];
    [books pressForDuration:1.0];
    [self press:app named:@"New Folder Inside" chinese:@"在其中新建文件夹"];
    XCUIElement *reading = [self renameNewFolder:app to:@"Reading"];
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([pin waitForExistenceWithTimeout:25]);
    [pin pressForDuration:1.0];
    [self press:app named:@"Pin to Space" chinese:@"固定到空间"];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([pin waitForExistenceWithTimeout:12]);
    [self dragGrip:pin atX:CGRectGetMaxX(pin.frame)-22 to:reading offset:0];
    [pin tap];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [books tap];
    XCTAssertTrue([pin waitForNonExistenceWithTimeout:6]);
    XCUIElement *alert = app.alerts.firstMatch;
    for (NSUInteger attempt = 0; attempt < 2; ++attempt) {
        [books pressForDuration:1.0];
        [self press:app named:@"Delete Folder" chinese:@"删除文件夹"];
        XCTAssertTrue([alert waitForExistenceWithTimeout:6]);
        XCTAssertTrue([alert.label containsString:@"Books"]);
        XCTAssertEqual(alert.buttons.count, 2);
        XCUIElement *cancel = [alert.buttons matchingPredicate:
            [NSPredicate predicateWithFormat:@"label IN %@",@[@"Cancel",@"取消"]]].firstMatch;
        XCUIElement *remove = [alert.buttons matchingPredicate:
            [NSPredicate predicateWithFormat:@"label IN %@",@[@"Delete Folder",@"删除文件夹"]]].firstMatch;
        XCTAssertTrue(cancel.exists && remove.exists);
        if (attempt == 0) {
            [self capture:@"Confirm folder deletion"];
            [cancel tap];
            XCTAssertTrue([alert waitForNonExistenceWithTimeout:6]);
            [books tap];
            XCTAssertTrue([pin waitForExistenceWithTimeout:6]);
            XCTAssertTrue(reading.exists && body.exists);
            [self capture:@"Cancel keeps website"];
        } else {
            [remove tap];
        }
    }
    XCTAssertTrue([books waitForNonExistenceWithTimeout:6]);
    XCTAssertFalse(reading.exists || pin.exists);
    XCTAssertTrue([body waitForNonExistenceWithTimeout:8]);
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:8]);
    [self capture:@"Folder deleted"];
    [self backgroundAndRelaunch:app];
    XCTAssertFalse(books.exists || reading.exists || pin.exists);
}

- (void)testPinFolder {
    XCUIApplication *app = [self openPreview];
    XCUIElement *pin = app.buttons[@"Example Domain"].firstMatch;
    XCUIElement *folder = [self button:app named:@"New Folder" chinese:@"新建文件夹"];
    XCTAssertFalse(pin.exists || folder.exists, @"Use an empty workspace");
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([pin waitForExistenceWithTimeout:25]);
    [pin pressForDuration:1.0];
    [self press:app named:@"Pin to Space" chinese:@"固定到空间"];
    [self menu:app choose:@"New Folder" chinese:@"新建文件夹"];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([folder waitForExistenceWithTimeout:12]);
    XCTAssertTrue(pin.exists);
    NSLog(@"Folder before %@ / %@", NSStringFromCGRect(folder.frame), NSStringFromCGRect(pin.frame));
    XCTAssertEqualWithAccuracy(folder.frame.size.height, 36, 1);
    XCTAssertEqualWithAccuracy(fabs(CGRectGetMidY(folder.frame)-CGRectGetMidY(pin.frame)), 46, 1);
    [self capture:@"Folder before"];
    XCUICoordinate *grip = [pin coordinateWithNormalizedOffset:CGVectorMake(.86,.5)];
    [grip pressForDuration:.12 thenDragToCoordinate:[grip coordinateWithOffset:
        CGVectorMake(0,CGRectGetMidY(folder.frame)-CGRectGetMidY(pin.frame))]];
    NSLog(@"Folder after %@ / %@", NSStringFromCGRect(folder.frame), NSStringFromCGRect(pin.frame));
    // Indentation is inside the full-width row. Collapse proves ownership.
    XCTAssertEqualWithAccuracy(CGRectGetMidY(pin.frame)-CGRectGetMidY(folder.frame), 46, 1);
    [self capture:@"Folder expanded"];
    [folder tap];
    XCTAssertTrue([pin waitForNonExistenceWithTimeout:5]);
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([folder waitForExistenceWithTimeout:12]);
    XCTAssertFalse(pin.exists);
    [self capture:@"Folder collapsed"];
    [folder tap];
    XCTAssertTrue([pin waitForExistenceWithTimeout:5]);
    [pin tap];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [self capture:@"Folder opened"];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([folder waitForExistenceWithTimeout:12]);
    [pin pressForDuration:1.0];
    [self press:app named:@"Remove Pin" chinese:@"取消固定"];
    XCTAssertTrue([pin waitForNonExistenceWithTimeout:6]);
    [folder pressForDuration:1.0];
    [self press:app named:@"Delete Folder" chinese:@"删除文件夹"];
    XCTAssertTrue([folder waitForNonExistenceWithTimeout:6]);
    [self capture:@"Folder removed"];
}

- (void)testPinReorder {
    XCUIApplication *app = [self openPreview];
    [self savePair:app action:@"Pin to Space" chinese:@"固定到空间"];
    XCUIElement *a = app.buttons[@"Example Domain"].firstMatch;
    XCUIElement *b = app.buttons[@"Example Domains"].firstMatch;
    CGFloat delta = CGRectGetMidY(b.frame) - CGRectGetMidY(a.frame);
    XCTAssertEqualWithAccuracy(fabs(delta), 46, 1);
    [self capture:@"Pins before"];
    [[a coordinateWithNormalizedOffset:CGVectorMake(.86,.5)] pressForDuration:0.12 thenDragToCoordinate:
        [b coordinateWithNormalizedOffset:CGVectorMake(.86,.5)]];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([a waitForExistenceWithTimeout:12]);
    [self capture:@"Pins restored"];
    XCTAssertEqualWithAccuracy(CGRectGetMidY(a.frame) - CGRectGetMidY(b.frame), delta, 1);
    [b tap];
    XCUIElement *link = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    [self capture:@"Pin opened"];
    [link tap];
    XCUIElement *detail = app.buttons[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([detail waitForExistenceWithTimeout:25]);
    [a tap];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [detail tap];
    XCTAssertTrue([body waitForNonExistenceWithTimeout:10]);
    [self press:app named:@"Back" chinese:@"后退"];
    XCTAssertTrue([link waitForExistenceWithTimeout:15]);
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([a waitForExistenceWithTimeout:12]);
    [self removePair:app action:@"Remove Pin" chinese:@"取消固定"];
}
// Same fixture with :total = 81. Force the drag source out of the
// rendered rows in both directions, then verify the persisted order.
#if AGC_TEST_FAVORITE_LONG
- (void)testFavoriteLongGrid {
    XCUIApplication *app = [self openPreview];
    XCUIElement *first = app.buttons[@"Tile 01"].firstMatch;
    XCUIElement *second = app.buttons[@"Tile 02"].firstMatch;
    XCUIElement *tail = app.buttons[@"Tile 81"].firstMatch;
    XCTAssertTrue([first waitForExistenceWithTimeout:10]);
    CGRect start = first.frame;
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    CGRect fixed = address.frame;
    XCTAssertFalse(tail.exists);
    XCUICoordinate *grip = [first coordinateWithNormalizedOffset:CGVectorMake(.5,.5)];
    [grip pressForDuration:0.31 thenDragToCoordinate:[grip coordinateWithOffset:CGVectorMake(0,127)]
              withVelocity:220 thenHoldForDuration:2.6];
    XCTAssertTrue([tail waitForExistenceWithTimeout:5]);
    XCTAssertTrue([first waitForExistenceWithTimeout:5]);
    NSLog(@"Long bottom 01 %@ 81 %@",NSStringFromCGRect(first.frame),NSStringFromCGRect(tail.frame));
    XCTAssertEqualWithAccuracy(CGRectGetMinX(tail.frame),CGRectGetMinX(start)+189,1);
    XCTAssertEqualWithAccuracy(CGRectGetMinY(first.frame),CGRectGetMinY(start)+112,1);
    XCTAssertFalse(second.exists);
    XCTAssertTrue(CGRectEqualToRect(address.frame, fixed));
    [self capture:@"Long bottom"];
    XCUICoordinate *back = [first coordinateWithNormalizedOffset:CGVectorMake(.5,.5)];
    [back pressForDuration:0.31 thenDragToCoordinate:[back coordinateWithOffset:CGVectorMake(0,-127)]
              withVelocity:220 thenHoldForDuration:2.6];
    XCTAssertTrue([first waitForExistenceWithTimeout:5]);
    XCTAssertTrue([second waitForExistenceWithTimeout:5]);
    XCTAssertFalse(tail.exists);
    XCTAssertEqualWithAccuracy(CGRectGetMinX(second.frame),CGRectGetMinX(start)+63,1);
    XCTAssertEqualWithAccuracy(CGRectGetMinY(first.frame),CGRectGetMinY(start),1);
    [self capture:@"Long returned"];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([first waitForExistenceWithTimeout:10]);
    XCTAssertTrue(CGRectEqualToRect(first.frame,start));
    XCTAssertFalse(tail.exists);
    XCTAssertEqual(app.webViews.count,0);
}
#endif

// Opt-in: 13 named Favorites in a disposable preview (see README).
#if AGC_TEST_FAVORITE_OVERFLOW
- (void)testFavoriteOverflow {
    XCUIApplication *app = [self openPreview];
    XCUIElement *first = app.buttons[@"Tile 01"].firstMatch;
    XCUIElement *fifth = app.buttons[@"Tile 05"].firstMatch;
    XCUIElement *ninth = app.buttons[@"Tile 09"].firstMatch;
    XCUIElement *last = app.buttons[@"Tile 13"].firstMatch;
    XCTAssertTrue([ninth waitForExistenceWithTimeout:10]);
    CGRect a = first.frame, b = ninth.frame;
    XCTAssertEqualWithAccuracy(CGRectGetMinY(b)-CGRectGetMinY(a),112,1);
    [self capture:@"Overflow top"];
    [ninth pressForDuration:0.08 thenDragToElement:first];
    NSPredicate *bottom = [NSPredicate predicateWithBlock:^BOOL(id obj, NSDictionary *bindings) {
        return last.exists && fabs(CGRectGetMinY(last.frame) - CGRectGetMinY(b)) <= 1 &&
               fifth.exists && fabs(CGRectGetMinY(fifth.frame) - CGRectGetMinY(a)) <= 1;
    }];
    XCTNSPredicateExpectation *scrolled = [[XCTNSPredicateExpectation alloc] initWithPredicate:bottom object:app];
    XCTWaiterResult result = [XCTWaiter waitForExpectations:@[scrolled] timeout:6];
    [self capture:@"Overflow bottom"];
    NSLog(@"Overflow 05 %@ 09 %@ 13 %@",NSStringFromCGRect(fifth.frame),NSStringFromCGRect(ninth.frame),
          last.exists ? NSStringFromCGRect(last.frame) : @"absent");
    XCTAssertEqual(result, XCTWaiterResultCompleted, @"Swipe across tiles should scroll, not move the source");
    XCTAssertEqual(app.webViews.count, 0);
    [last tap];
    XCTAssertTrue([app.webViews.staticTexts[@"Example Domains"].firstMatch waitForExistenceWithTimeout:30]);
    [self capture:@"Overflow opened"];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([first waitForExistenceWithTimeout:10]);
    XCTAssertEqualWithAccuracy(CGRectGetMinY(first.frame),CGRectGetMinY(a),1);
    XCTAssertEqualWithAccuracy(CGRectGetMinY(ninth.frame),CGRectGetMinY(b),1);

    // Hold, then drag into the bottom edge. Drop onto the newly revealed
    // fourth row, restart, and bring the first tile back from the bottom.
    XCUICoordinate *start = [first coordinateWithNormalizedOffset:CGVectorMake(.5,.5)];
    [start pressForDuration:0.31 thenDragToCoordinate:[start coordinateWithOffset:CGVectorMake(0,125)]
               withVelocity:220 thenHoldForDuration:0.8];
    XCTAssertTrue([first waitForExistenceWithTimeout:5]);
    [self capture:@"Overflow moved"];
    NSLog(@"Overflow move 01 %@ 13 %@",NSStringFromCGRect(first.frame),NSStringFromCGRect(last.frame));
    XCTAssertEqualWithAccuracy(CGRectGetMinY(first.frame),CGRectGetMinY(b),1);
    XCTAssertEqualWithAccuracy(CGRectGetMinX(first.frame),CGRectGetMinX(a),1);
    XCTAssertEqualWithAccuracy(CGRectGetMinX(last.frame),CGRectGetMinX(a)+189,1);
    [self backgroundAndRelaunch:app];
    XCUIElement *second = app.buttons[@"Tile 02"].firstMatch;
    XCTAssertTrue([second waitForExistenceWithTimeout:10]);
    XCTAssertEqualWithAccuracy(CGRectGetMinX(second.frame),CGRectGetMinX(a),1);
    XCTAssertEqualWithAccuracy(CGRectGetMinY(second.frame),CGRectGetMinY(a),1);
    [app.buttons[@"Tile 10"].firstMatch pressForDuration:0.08 thenDragToElement:second];
    XCTAssertTrue([first waitForExistenceWithTimeout:6]);
    XCTAssertEqualWithAccuracy(CGRectGetMinY(first.frame),CGRectGetMinY(b),1);
    XCUICoordinate *back = [first coordinateWithNormalizedOffset:CGVectorMake(.5,.5)];
    [back pressForDuration:0.31 thenDragToCoordinate:[back coordinateWithOffset:CGVectorMake(0,-125)]
              withVelocity:220 thenHoldForDuration:0.8];
    XCTAssertTrue([first waitForExistenceWithTimeout:6]);
    [self capture:@"Overflow returned"];
    XCTAssertEqualWithAccuracy(CGRectGetMinY(first.frame),CGRectGetMinY(a),1);
    XCTAssertEqualWithAccuracy(CGRectGetMinX(second.frame),CGRectGetMinX(a)+63,1);
    XCUICoordinate *outside = [fifth coordinateWithNormalizedOffset:CGVectorMake(.5,.5)];
    [outside pressForDuration:0.31 thenDragToCoordinate:[outside coordinateWithOffset:CGVectorMake(300,0)]];
    XCTAssertEqualWithAccuracy(CGRectGetMinX(fifth.frame),CGRectGetMinX(a),1);
    [fifth pressForDuration:1.0];
    XCUIElement *remove = [self button:app named:@"Remove Favorite" chinese:@"移除收藏"];
    XCTAssertTrue([remove waitForExistenceWithTimeout:5]);
    [self capture:@"Overflow menu"];
    [[app coordinateWithNormalizedOffset:CGVectorMake(.8,.5)] tap];
    XCTAssertTrue([remove waitForNonExistenceWithTimeout:5]);
    XCTAssertEqual(app.webViews.count,0);
}
#endif

// Opt-in: five public documents and an initially empty Favorites grid.
#if AGC_TEST_FAVORITE_GRID
- (void)testFavoriteGrid {
    XCUIApplication *app = [self openPreview];
    NSArray *sites = @[
        @[@"example.com", @"Example Domain"],
        @[@"docs.python.org/3/tutorial/", @"The Python Tutorial"],
        @[@"www.php.net/manual/en/index.php", @"Preface"],
        @[@"developer.mozilla.org/en-US/docs/Web/HTML", @"HTML"],
        @[@"www.iana.org/help/example-domains", @"Example Domains"],
    ];
    NSMutableArray<NSString *> *labels = [NSMutableArray array];
    for (NSArray *site in sites) {
        if (labels.count) [self press:app named:@"New Tab" chinese:@"新标签页"];
        [self navigate:app to:site[0]];
        XCUIElement *row = [app.buttons matchingPredicate:
            [NSPredicate predicateWithFormat:@"label CONTAINS[c] %@", site[1]]].firstMatch;
        XCTAssertTrue([row waitForExistenceWithTimeout:35], @"No title for %@",site[0]);
        [labels addObject:row.label];
        if (labels.count > 1) [row pressForDuration:1.0];
        [self press:app named:@"Add to Favorites" chinese:@"添加到收藏"];
    }
    [self backgroundAndRelaunch:app];
    XCUIElement *first = app.buttons[labels.firstObject].firstMatch;
    XCUIElement *last = app.buttons[labels.lastObject].firstMatch;
    XCTAssertTrue([last waitForExistenceWithTimeout:15]);
    CGRect a = first.frame, b = last.frame;
    NSLog(@"Grid start %@ / %@", NSStringFromCGRect(a), NSStringFromCGRect(b));
    XCTAssertEqualWithAccuracy(CGRectGetMinY(b)-CGRectGetMinY(a), 56, 1);
    XCTAssertEqualWithAccuracy(CGRectGetMinX(a), CGRectGetMinX(b), 1);
    [self capture:@"Grid before"];
    [last pressForDuration:0.12 thenDragToElement:first];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([last waitForExistenceWithTimeout:15]);
    NSLog(@"Grid end %@ / %@", NSStringFromCGRect(first.frame), NSStringFromCGRect(last.frame));
    XCTAssertEqualWithAccuracy(CGRectGetMinY(last.frame), CGRectGetMinY(a), 1);
    XCTAssertEqualWithAccuracy(CGRectGetMinX(first.frame)-CGRectGetMinX(a), 63, 1);
    [self capture:@"Grid restored"];
    for (NSString *label in labels) {
        XCUIElement *tile = app.buttons[label].firstMatch;
        [tile pressForDuration:1.0];
        [self press:app named:@"Remove Favorite" chinese:@"移除收藏"];
        XCTAssertTrue([tile waitForNonExistenceWithTimeout:6]);
    }
}
#endif

- (void)testFavoriteReorder {
    XCUIApplication *app = [self openPreview];
    [self savePair:app action:@"Add to Favorites" chinese:@"添加到收藏"];
    XCUIElement *a = app.buttons[@"Example Domain"].firstMatch;
    XCUIElement *b = app.buttons[@"Example Domains"].firstMatch;
    CGFloat delta = CGRectGetMidX(b.frame) - CGRectGetMidX(a.frame);
    NSLog(@"Tiles before %@ / %@", NSStringFromCGRect(a.frame), NSStringFromCGRect(b.frame));
    XCTAssertGreaterThan(fabs(delta), 48);
    [self capture:@"Tiles before"];
    [a pressForDuration:0.12 thenDragToElement:b];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([a waitForExistenceWithTimeout:12]);
    XCTAssertTrue([b waitForExistenceWithTimeout:12]);
    XCTAssertEqual(app.webViews.count, 0, @"Dormant tiles must not open a website to retrieve their icons");
    [self capture:@"Tiles restored"];
    XCTAttachment *tileIcon = [XCTAttachment attachmentWithScreenshot:b.screenshot];
    tileIcon.name = @"IANA cold tile";
    tileIcon.lifetime = XCTAttachmentLifetimeKeepAlways;
    [self addAttachment:tileIcon];
    NSLog(@"Tiles after %@ / %@", NSStringFromCGRect(a.frame), NSStringFromCGRect(b.frame));
    CGFloat moved = CGRectGetMidX(a.frame) - CGRectGetMidX(b.frame);
    XCUICoordinate *tile = [a coordinateWithNormalizedOffset:CGVectorMake(.5,.5)];
    [tile pressForDuration:0.12 thenDragToCoordinate:[tile coordinateWithOffset:CGVectorMake(280,0)]];
    XCTAssertTrue([self startSearch:app].hittable);
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([a waitForExistenceWithTimeout:12]);
    XCTAssertEqualWithAccuracy(CGRectGetMidX(a.frame) - CGRectGetMidX(b.frame), moved, 1);
    [a tap];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [self capture:@"Favorite opened"];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([a waitForExistenceWithTimeout:12]);
    [self removePair:app action:@"Remove Favorite" chinese:@"移除收藏"];
    XCTAssertEqualWithAccuracy(moved, delta, 1);
}
- (void)testSavedAddressMatch {
    XCUIApplication *app = [self openPreview];
    XCUIElement *tab = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertFalse(tab.exists);
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([tab waitForExistenceWithTimeout:25]);
    [self press:app named:@"Add to Favorites" chinese:@"添加到收藏"];
    XCTAssertTrue([[self button:app named:@"Add to Favorites" chinese:@"添加到收藏"] waitForNonExistenceWithTimeout:6]);
    [app terminate];
    [app launch];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:15]);
    [self press:app named:@"Address" chinese:@"地址"];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:8]);
    [app typeText:@"exam"];
    XCUIElement *panel = [self button:app named:@"Address Search Panel" chinese:@"地址搜索面板"];
    [self expectationForPredicate:[NSPredicate predicateWithBlock:^BOOL(XCUIElement *item, NSDictionary *bindings) {
        return item.exists && CGRectGetHeight(item.frame) > 140;
    }] evaluatedWithObject:panel handler:nil];
    [self waitForExpectationsWithTimeout:8 handler:nil];
    [self capture:@"Local address matches"];
    [[[panel coordinateWithNormalizedOffset:CGVectorMake(.6,0)] coordinateWithOffset:CGVectorMake(0,123)] tap];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [tab pressForDuration:1.0];
    [self press:app named:@"Remove Favorite" chinese:@"移除收藏"];
    XCTAssertTrue([[self button:app named:@"Add to Favorites" chinese:@"添加到收藏"] waitForExistenceWithTimeout:10]);
}

- (void)testSavedSites {
    XCUIApplication *app = [self openPreview];
    XCUIElement *tab = app.buttons[@"Example Domain"].firstMatch;
    XCUIElement *renamed = app.buttons[@"Example Domain 282"].firstMatch;
    XCTAssertFalse(tab.exists || renamed.exists, @"Use an empty saved-items catalog");
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([tab waitForExistenceWithTimeout:25]);
    XCUIElement *add = [self button:app named:@"Add to Favorites" chinese:@"添加到收藏"];
    XCTAssertTrue([add waitForExistenceWithTimeout:8]);
    XCTAssertGreaterThanOrEqual(add.frame.size.height, 44);
    [self capture:@"Add favorite"];
    [add tap];
    XCTAssertTrue([add waitForNonExistenceWithTimeout:6]);
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([tab waitForExistenceWithTimeout:12]);
    [tab pressForDuration:1.0];
    [self press:app named:@"Rename…" chinese:@"重命名…"];
    XCUIElement *field = app.alerts.textFields.firstMatch;
    XCTAssertTrue([field waitForExistenceWithTimeout:6]);
    XCTAssertEqualObjects(field.value, @"Example Domain");
    [field typeText:@" 282"];
    [self capture:@"Rename favorite"];
    [self press:app named:@"OK" chinese:@"好"];
    XCTAssertTrue([renamed waitForExistenceWithTimeout:8]);
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([renamed waitForExistenceWithTimeout:12]);
    [self capture:@"Restored favorite"];
    [renamed pressForDuration:1.0];
    [self press:app named:@"Rename…" chinese:@"重命名…"];
    XCTAssertTrue([field waitForExistenceWithTimeout:6]);
    [field typeText:@" cancelled"];
    [self press:app named:@"Cancel" chinese:@"取消"];
    XCTAssertTrue([field waitForNonExistenceWithTimeout:6]);
    XCTAssertTrue(renamed.exists);
    [renamed pressForDuration:1.0];
    [self press:app named:@"Remove Favorite" chinese:@"移除收藏"];
    XCTAssertTrue([renamed waitForNonExistenceWithTimeout:8]);
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([tab waitForExistenceWithTimeout:25]);
    [tab pressForDuration:1.0];
    [self press:app named:@"Pin to Space" chinese:@"固定到空间"];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([tab waitForExistenceWithTimeout:12]);
    XCTAssertEqualWithAccuracy(tab.frame.size.height, 36, 1);
    [self capture:@"Restored pin"];
    [tab pressForDuration:1.0];
    [self press:app named:@"Remove Pin" chinese:@"取消固定"];
    XCTAssertTrue([tab waitForNonExistenceWithTimeout:8]);
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:15]);
    XCTAssertFalse(tab.exists || renamed.exists);
}

- (void)testEditPinnedAddress {
    XCUIApplication *app = [self openPreview];
    XCUIElement *renamed = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertFalse(renamed.exists, @"Use a clean catalog");
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([renamed waitForExistenceWithTimeout:25]);
    [renamed pressForDuration:1.0];
    [self press:app named:@"Add to Favorites" chinese:@"添加到收藏"];
    XCUIElement *field = app.alerts.textFields.firstMatch;
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([renamed waitForExistenceWithTimeout:12]);
    [renamed pressForDuration:1.0];
    [self press:app named:@"Edit Pinned Page" chinese:@"编辑固定页面"];
    [self press:app named:@"Edit Pinned URL…" chinese:@"编辑固定网址…"];
    XCTAssertTrue([field waitForExistenceWithTimeout:6]);
    [field typeText:@" invalid"];
    XCUIElement *error = [app.alerts.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Enter a website address.", @"请输入网站地址。"]]].firstMatch;
    XCTAssertTrue([error waitForExistenceWithTimeout:6]);
    XCUIElement *ok = [self button:app named:@"OK" chinese:@"好"];
    XCTAssertTrue(ok.exists && !ok.enabled);
    [self capture:@"Invalid address"];
    [self press:app named:@"Cancel" chinese:@"取消"];
    XCTAssertTrue([field waitForNonExistenceWithTimeout:6]);
    [renamed pressForDuration:1.0];
    [self press:app named:@"Remove Favorite" chinese:@"移除收藏"];
    XCTAssertTrue([renamed waitForNonExistenceWithTimeout:8]);
}

// Public landing page only. Never tap, populate or submit an account field.
// Never choose a suggestion, read a field value, submit a form or change a provider.
- (void)testAutoFillFields {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"github.com/login"];
    XCUIElement *user = app.webViews.textFields.firstMatch;
    XCUIElement *password = app.webViews.secureTextFields.firstMatch;
    XCTAssertTrue([user waitForExistenceWithTimeout:25]);
    XCTAssertTrue([password waitForExistenceWithTimeout:10]);
    [password tap];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:10]);
    XCUIElement *provider = [app.buttons matchingPredicate:[NSPredicate predicateWithFormat:
        @"label IN {'Passwords','密码','AutoFill Password','自动填充密码','AutoFill','自动填充'}"]].firstMatch;
    NSLog(@"Password AutoFill accessory exposed: %d", [provider waitForExistenceWithTimeout:5]);
    XCTAssertTrue(password.exists);
}
#if AGC_TEST_AUTOFILL_SETTINGS
- (void)testAutoFillSettings {
    XCUIApplication *app = [self openPreview];
    [self menu:app choose:@"Password AutoFill…" chinese:@"自动填充密码…"];
    XCUIApplication *settings = [[XCUIApplication alloc] initWithBundleIdentifier:@"com.apple.Preferences"];
    XCTAssertTrue([settings waitForState:XCUIApplicationStateRunningForeground timeout:12]);
    XCUIElement *section = [[settings descendantsMatchingType:XCUIElementTypeAny] matchingPredicate:
        [NSPredicate predicateWithFormat:@"label CONTAINS[c] 'AutoFill' OR label CONTAINS '自动填充'"]].firstMatch;
    XCTAssertTrue([section waitForExistenceWithTimeout:8]);
    [app activate];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:10]);
    [self capture:@"Returned from AutoFill settings"];
}
#endif
- (void)testPublicLoginPage {
    XCUIApplication *app = [self openPreview];
    [self menu:app choose:@"Private Browsing" chinese:@"无痕浏览"];
    [self navigate:app to:@"github.com/login"];
    XCUIElement *user = app.webViews.textFields.firstMatch;
    XCUIElement *password = app.webViews.secureTextFields.firstMatch;
    XCTAssertTrue([user waitForExistenceWithTimeout:25]);
    XCTAssertTrue([password waitForExistenceWithTimeout:10]);
    XCTAssertFalse(app.keyboards.firstMatch.exists);
    [self press:app named:@"Close Private Tabs" chinese:@"关闭无痕标签页"];
    XCTAssertTrue([password waitForNonExistenceWithTimeout:10]);
}

- (void)testAuthorizationHistory {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:25]);
    [self navigate:app to:@"www.iana.org/help/example-domains#access_token=fixture"];
    XCTAssertTrue([app.webViews.links[@"Public Technical Identifiers"].firstMatch waitForExistenceWithTimeout:25]);
    [self press:app named:@"New Tab" chinese:@"新标签页"];
    [self press:app named:@"Library" chinese:@"资料库"];
    [self press:app named:@"History" chinese:@"历史记录"];
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:8]);
    XCTAssertFalse(app.buttons[@"Example Domains"].firstMatch.exists);
    [self capture:@"Callback omitted"];
}

// The translation provider receives only the public example.com address.
- (void)testTranslation {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *source = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([source waitForExistenceWithTimeout:25]);
    [self press:app named:@"More" chinese:@"更多"];
    XCUIElement *reader = [self button:app named:@"Reading" chinese:@"阅读"];
    XCTAssertTrue([reader waitForExistenceWithTimeout:8]);
    XCUIElement *translate = [self button:app named:@"Translate Page" chinese:@"翻译页面"];
    XCTAssertTrue(translate.exists);
    [translate tap];
    XCUIElement *consent = app.alerts.firstMatch;
    XCTAssertTrue([consent waitForExistenceWithTimeout:8]);
    [self capture:@"Translation consent"];
    [self press:app named:@"Cancel" chinese:@"取消"];
    XCTAssertTrue([consent waitForNonExistenceWithTimeout:8]);
    XCTAssertTrue(source.exists);
    [self menu:app choose:@"Translate Page" chinese:@"翻译页面"];
    XCTAssertTrue([consent waitForExistenceWithTimeout:8]);
    [self press:app named:@"Open in New Tab" chinese:@"在新标签页中打开"];
    XCUIElement *translation = [[app.webViews descendantsMatchingType:XCUIElementTypeAny] matchingPredicate:
        [NSPredicate predicateWithFormat:@"label CONTAINS '示例域' OR label CONTAINS '示例网域' OR label CONTAINS '该域名' OR label CONTAINS '此域名'"]].firstMatch;
    XCTAssertTrue([translation waitForExistenceWithTimeout:30]);
    XCUIElement *translatedTab = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH '示例域' OR label BEGINSWITH '示例网域'"]].firstMatch;
    XCTAssertTrue([translatedTab waitForExistenceWithTimeout:15]);
    [self capture:@"Translated page"];
    [app.buttons[@"Example Domain"].firstMatch tap];
    XCTAssertTrue([source waitForExistenceWithTimeout:10]);
    [self capture:@"Original page"];
}

- (void)testIndirectInput {
    XCUIApplication *app = [self openPreview];
    XCUIElement *add = [self button:app named:@"New Tab" chinese:@"新标签页"];
    [add hover];
    [self capture:@"Hover new tab"];
    XCTAssertTrue(add.exists && add.hittable, @"The shortcut hint must not rename the hovered button");
    [add click];
    XCUIElement *keyboard = app.keyboards.firstMatch;
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
    // New Tab is a draft, not a committed row. Give the fourth row its own
    // host so virtualization cannot silently switch the marker after a scroll.
    for (NSUInteger i = 0; i < 15; ++i) {
        if (i) [add tap];
        XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
        NSString *url = i == 3 ? @"example.org" : [NSString stringWithFormat:@"example.com/#%lu", (unsigned long)i];
        [self navigate:app to:url];
    }
    [self menu:app choose:@"Switch Tab" chinese:@"切换标签页"];
    XCUIElement *done = [self button:app named:@"Done" chinese:@"完成"];
    XCTAssertTrue([done waitForExistenceWithTimeout:10]);
    XCTAssertTrue([app.staticTexts[@"15"] waitForExistenceWithTimeout:6]);
    XCUIElement *marker = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"value == 'example.org'"]].firstMatch;
    XCTAssertTrue([marker waitForExistenceWithTimeout:8]);
    [self capture:@"Before wheel"];
    CGFloat y = CGRectGetMidY(marker.frame);
    [marker scrollByDeltaX:0 deltaY:180];
    [self capture:@"After wheel"];
    NSLog(@"Pointer wheel marker %.2f -> %.2f",y,CGRectGetMidY(marker.frame));
    [self waitForPan:marker from:y];
    XCTAssertTrue(done.exists);
    [done click];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:8]);
}
- (void)testAccessibleSheet {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [self menu:app choose:@"Switch Tab" chinese:@"切换标签页"];
    XCUIElement *done = [self button:app named:@"Done" chinese:@"完成"];
    XCTAssertTrue([done waitForExistenceWithTimeout:10]);
    [self capture:@"Accessible overview"];
    XCTAssertTrue([body waitForNonExistenceWithTimeout:5]);
    XCUIElement *select = [self button:app named:@"Switch Tab · Example Domain" chinese:@"切换标签页 · Example Domain"];
    XCUIElement *close = [self button:app named:@"Close Tab · Example Domain" chinese:@"关闭标签页 · Example Domain"];
    XCTAssertTrue(select.hittable && close.hittable);
    XCTAssertTrue([select.value containsString:@"example.com"]);
    XCTAssertTrue([select.value containsString:@"Current Tab"] || [select.value containsString:@"当前标签页"]);
    XCTAssertGreaterThanOrEqual(CGRectGetHeight(close.frame), 44);
    [done tap];
    [self capture:@"Dismissing overview"];
    XCUIElement *restored = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([restored waitForExistenceWithTimeout:10]);
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    XCTAssertEqualObjects(address.value, @"example.com");
    [self capture:@"Accessible page"];
}
- (void)testIdleInterval {
    XCUIApplication *app = [self openPreview];
    XCUIElement *picker = [self button:app named:@"Unload inactive tabs after" chinese:@"闲置标签页卸载时间"];
    [self menu:app choose:@"Switch Tab" chinese:@"切换标签页"];
    XCTAssertTrue([picker waitForExistenceWithTimeout:8]);
    NSString *original = picker.value;
    XCTAssertTrue(original.length > 0);
    BOOL disabled = [@[@"Never", @"永不"] containsObject:original];
    NSArray *choices = disabled ? @[@"15 minutes", @"15 分钟"] : @[@"Never", @"永不"];
    for (NSArray *options in @[choices, @[original]]) {
        [picker tap];
        XCUIElement *choice = [[app descendantsMatchingType:XCUIElementTypeAny] matchingPredicate:
            [NSPredicate predicateWithFormat:@"label IN %@", options]].firstMatch;
        XCTAssertTrue([choice waitForExistenceWithTimeout:8]);
        [self capture:@"Idle choices"];
        [choice tap];
        NSPredicate *changed = [NSPredicate predicateWithFormat:@"value IN %@", options];
        [self expectationForPredicate:changed evaluatedWithObject:picker handler:nil];
        [self waitForExpectationsWithTimeout:8 handler:nil];
        [self press:app named:@"Done" chinese:@"完成"];
        [app launch];
        XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:20]);
        [self menu:app choose:@"Switch Tab" chinese:@"切换标签页"];
        XCTAssertTrue([picker waitForExistenceWithTimeout:8]);
        XCTAssertTrue([options containsObject:picker.value]);
        [self capture:@"Persisted idle interval"];
    }
    [self press:app named:@"Done" chinese:@"完成"];
}
- (void)testOverview {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *title = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([title waitForExistenceWithTimeout:25]);
    [self menu:app choose:@"Switch Tab" chinese:@"切换标签页"];
    XCUIElement *done = [self button:app named:@"Done" chinese:@"完成"];
    XCTAssertTrue([done waitForExistenceWithTimeout:10]);
    [self capture:@"Tab preview"];
    [done tap];
    [self press:app named:@"New Tab" chinese:@"新标签页"];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:8]);
    [app typeText:@"www.iana.org/help/example-domains\n"];
    XCTAssertTrue([app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch waitForExistenceWithTimeout:25]);
    [self menu:app choose:@"Switch Tab" chinese:@"切换标签页"];
    XCUIElement *select = [self button:app named:@"Switch Tab · Example Domain" chinese:@"切换标签页 · Example Domain"];
    XCTAssertTrue([select waitForExistenceWithTimeout:10]);
    [self capture:@"Tab overview"];
    [select tap];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:10]);
    [self capture:@"Selected preview"];
    [self menu:app choose:@"Switch Tab" chinese:@"切换标签页"];
    [self press:app named:@"Close Tab · Example Domain" chinese:@"关闭标签页 · Example Domain"];
    XCTAssertTrue([[self button:app named:@"Switch Tab · Example Domain" chinese:@"切换标签页 · Example Domain"]
        waitForNonExistenceWithTimeout:8]);
    [self capture:@"Removed preview"];
    [self press:app named:@"Done" chinese:@"完成"];
    XCTAssertTrue([app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch waitForExistenceWithTimeout:15]);
}
- (void)testReader {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [self menu:app choose:@"Reading" chinese:@"阅读"];
    XCUIElement *done = [self button:app named:@"Done" chinese:@"完成"];
    XCTAssertTrue([done waitForExistenceWithTimeout:10]);
    XCUIElement *paragraph = [app.otherElements matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([paragraph waitForExistenceWithTimeout:8]);
    [self capture:@"Reader"];
    [self press:app named:@"Zoom In" chinese:@"放大"];
    [self capture:@"Larger text"];
    [done tap];
    XCTAssertTrue([body waitForExistenceWithTimeout:10]);
    [self press:app named:@"Find in page" chinese:@"在页面中查找"];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:8]);
    [self press:app named:@"Close Find" chinese:@"关闭查找"];
    XCTAssertTrue([app.keyboards.firstMatch waitForNonExistenceWithTimeout:8]);
    XCTAssertFalse(done.exists);
    [self capture:@"Back to article"];
}

- (void)testPrintPage {
    [self printPageWithExport:NO];
}

- (void)testExportWebPDF {
    [self printPageWithExport:YES];
}

- (void)printPageWithExport:(BOOL)exportPDF {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [self menu:app choose:@"Print…" chinese:@"打印…"];
    XCUIElement *printer = [[app descendantsMatchingType:XCUIElementTypeAny] matchingPredicate:
        [NSPredicate predicateWithFormat:@"label CONTAINS[c] 'printer' OR label CONTAINS '打印机'"]].firstMatch;
    XCTAssertTrue([printer waitForExistenceWithTimeout:12]);
    [self capture:@"Print options"];
    if (exportPDF) {
        [self press:app named:@"Share" chinese:@"共享"];
        XCUIElement *files = [[app descendantsMatchingType:XCUIElementTypeAny] matchingPredicate:
            [NSPredicate predicateWithFormat:@"label CONTAINS[c] 'Save to Files' OR (label CONTAINS '文件' AND label CONTAINS '存')"]].firstMatch;
        XCTAssertTrue([files waitForExistenceWithTimeout:12]);
        [self capture:@"Print PDF share"];
        [files tap];
        XCUIElement *save = [self button:app named:@"Save" chinese:@"保存"];
        XCTAssertTrue([save waitForExistenceWithTimeout:12]);
        [self capture:@"Web PDF Files"];
        [self press:app named:@"Cancel" chinese:@"取消"];
        XCTAssertTrue([save waitForNonExistenceWithTimeout:10]);
        if (files.exists) {
            [[app coordinateWithNormalizedOffset:CGVectorMake(.17,.5)] tap];
            XCTAssertTrue([files waitForNonExistenceWithTimeout:8]);
        }
        XCTAssertTrue([printer waitForExistenceWithTimeout:8]);
    }
    XCUIElement *dismiss = [app.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN {'Close','Cancel','关闭','取消'}"]].firstMatch;
    XCTAssertTrue([dismiss waitForExistenceWithTimeout:6]);
    [dismiss tap];
    XCTAssertTrue([printer waitForNonExistenceWithTimeout:8]);
    XCTAssertTrue(body.exists);
}

- (void)testSharePage {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [self menu:app choose:@"Share" chinese:@"共享"];
    XCUIElement *copy = [[app descendantsMatchingType:XCUIElementTypeAny] matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN {'Copy', '拷贝', '复制'}"]].firstMatch;
    XCTAssertTrue([copy waitForExistenceWithTimeout:12]);
    [self capture:@"System Share"];
    [[app coordinateWithNormalizedOffset:CGVectorMake(0.95,0.1)] tap];
    XCTAssertTrue([copy waitForNonExistenceWithTimeout:8]);
    XCTAssertTrue(body.exists);
}

- (void)testSleepAndWake {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    XCUIElement *tab = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([tab waitForExistenceWithTimeout:8]);
    [self press:app named:@"New Tab" chinese:@"新标签页"];
    XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:10]);
    [self menu:app choose:@"Unload Inactive Tabs" chinese:@"卸载闲置的标签页"];
    XCTAssertTrue([body waitForNonExistenceWithTimeout:8]);
    [self capture:@"Idle tab retained"];
    [tab tap];
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [self capture:@"Awake tab"];
}

- (void)testReopenFromHistory {
    XCUIApplication *app = [self openPreview];
    [self press:app named:@"New Tab" chinese:@"新标签页"];
    [self navigate:app to:@"example.com"];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [self press:app named:@"Close Tab" chinese:@"关闭标签页"];
    XCTAssertTrue([body waitForNonExistenceWithTimeout:8]);
    [self press:app named:@"Library" chinese:@"资料库"];
    [self press:app named:@"History" chinese:@"历史记录"];
    [self press:app named:@"Reopen Closed Tab" chinese:@"重新打开关闭的标签页"];
    XCUIElement *entry = app.buttons[@"Example Domain — example.com"].firstMatch;
    XCTAssertTrue([entry waitForExistenceWithTimeout:8]);
    [self capture:@"Recently closed"];
    [entry tap];
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    [self press:app named:@"Library" chinese:@"资料库"];
    [self press:app named:@"History" chinese:@"历史记录"];
    XCTAssertFalse([self button:app named:@"Reopen Closed Tab" chinese:@"重新打开关闭的标签页"].exists);
}

- (void)testKeepHistory {
    XCUIApplication *app = [self openPreview];
    NSString *save = @"Save new visits on this iPad", *zhSave = @"在此 iPad 上保存新访问记录";
    NSString *stop = @"Stop saving and clear all history", *zhStop = @"停止保存并清除所有历史记录";
    void (^history)(void) = ^{
        [self press:app named:@"Library" chinese:@"资料库"];
        [self press:app named:@"History" chinese:@"历史记录"];
    };
    void (^change)(NSString *,NSString *) = ^(NSString *title,NSString *zh){
        [self press:app named:title chinese:zh];
        XCUIElement *confirm = [app.alerts.buttons matchingPredicate:
            [NSPredicate predicateWithFormat:@"label IN %@", @[title, zh]]].firstMatch;
        XCTAssertTrue([confirm waitForExistenceWithTimeout:8]);
        [confirm tap];
    };
    history();
    change(save,zhSave);
    XCTAssertTrue([[self button:app named:stop chinese:zhStop] waitForExistenceWithTimeout:8]);
    [self press:app named:@"Back" chinese:@"后退"];
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:25]);
    [app terminate];
    [app launch];
    history();
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:10]);
    [self capture:@"Visits after restart"];
    change(stop,zhStop);
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForNonExistenceWithTimeout:8]);
    [app terminate];
    [app launch];
    history();
    XCTAssertTrue([[self button:app named:save chinese:zhSave] waitForExistenceWithTimeout:8]);
    XCTAssertFalse(app.buttons[@"Example Domain"].firstMatch.exists);
}

- (void)testHistory {
    XCUIApplication *app = [self openPreview];
    [self menu:app choose:@"Private Browsing" chinese:@"无痕浏览"];
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCTAssertTrue([app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch waitForExistenceWithTimeout:25]);
    [self press:app named:@"Close Private Tabs" chinese:@"关闭无痕标签页"];
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:25]);
    [self press:app named:@"New Tab" chinese:@"新标签页"];
    [self press:app named:@"Library" chinese:@"资料库"];
    [self press:app named:@"History" chinese:@"历史记录"];
    XCUIElement *visit = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([visit waitForExistenceWithTimeout:8]);
    XCTAssertFalse(app.buttons[@"Example Domains"].firstMatch.exists);
    [self press:app named:@"Search history..." chinese:@"搜索历史记录…"];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:8]);
    [app typeText:@"example.com"];
    XCTAssertTrue([visit waitForExistenceWithTimeout:8]);
    [self capture:@"History search"];
    [visit tap];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:20]);
    [self capture:@"History reopened"];
    [self press:app named:@"Actions" chinese:@"操作"];
    [self press:app named:@"Remove from History" chinese:@"从历史记录中移除"];
    XCTAssertTrue([visit waitForNonExistenceWithTimeout:8]);
    [self press:app named:@"Back" chinese:@"后退"];
    [self press:app named:@"Reload" chinese:@"重新载入"];
    [self press:app named:@"Library" chinese:@"资料库"];
    [self press:app named:@"History" chinese:@"历史记录"];
    XCTAssertTrue([visit waitForExistenceWithTimeout:10]);
    [self press:app named:@"Clear History" chinese:@"清除历史记录"];
    [self press:app named:@"Cancel" chinese:@"取消"];
    XCTAssertTrue(visit.exists);
    [self press:app named:@"Clear History" chinese:@"清除历史记录"];
    XCUIElement *confirm = [app.alerts.buttons matchingPredicate:
        [NSPredicate predicateWithFormat:@"label IN %@", @[@"Clear History", @"清除历史记录"]]].firstMatch;
    XCTAssertTrue([confirm waitForExistenceWithTimeout:8]);
    [self capture:@"Clear visits"];
    [confirm tap];
    XCTAssertTrue([visit waitForNonExistenceWithTimeout:8]);
    XCTAssertTrue(body.exists);
}

- (XCUIElement *)dockItem:(XCUIApplication *)app named:(NSString *)name {
    for (XCUIElement *button in [app.buttons matchingIdentifier:name].allElementsBoundByIndex) {
        if (CGRectGetMidY(button.frame) > CGRectGetMinY(app.frame) + app.frame.size.height * .9) return button;
    }
    XCTFail(@"Missing dock item %@", name);
    return nil;
}
- (CGFloat)dockX:(XCUIApplication *)app named:(NSString *)name {
    return CGRectGetMidX([self dockItem:app named:name].frame);
}
- (void)editTheme:(XCUIApplication *)app {
    [self press:app named:@"Space Actions" chinese:@"空间操作"];
    [self press:app named:@"Edit Theme Color…" chinese:@"编辑主题颜色…"];
}
- (void)testSidebarContextActions {
    XCUIApplication *app = [self openPreview];
    XCUIElement *heading = app.buttons[@"Personal"].firstMatch;
    XCTAssertLessThan(CGRectGetMidY(heading.frame), CGRectGetMidY(app.frame));
    [heading pressForDuration:0.9];
    XCTAssertTrue([[self button:app named:@"Rename Space…" chinese:@"重命名空间…"] waitForExistenceWithTimeout:6]);
    [self capture:@"Space context"];
    [self press:app named:@"Edit Theme Color…" chinese:@"编辑主题颜色…"];
    [self press:app named:@"Done" chinese:@"完成"];
    [self navigate:app to:@"example.com"];
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    XCTAssertTrue([[self button:app named:@"Reload" chinese:@"重新载入"] waitForExistenceWithTimeout:20]);
    [address pressForDuration:0.9];
    [self capture:@"Address context"];
    XCTAssertTrue([[self button:app named:@"Copy Link" chinese:@"拷贝链接"] waitForExistenceWithTimeout:6]);
    XCTAssertTrue([self button:app named:@"Site Settings" chinese:@"网站设置"].exists);
    [self press:app named:@"Site Settings" chinese:@"网站设置"];
    [self press:app named:@"Cancel" chinese:@"取消"];
    XCTAssertTrue([app.webViews.firstMatch waitForExistenceWithTimeout:6]);
    XCTAssertFalse(app.keyboards.firstMatch.exists);
}

- (void)testSpaceAppearance {
    XCUIApplication *app = [self openPreview];
    XCUIElement *space = app.buttons[@"Tint297"].firstMatch;
    XCTAssertFalse(space.exists);
    [self menu:app choose:@"New Space" chinese:@"新建空间"];
    XCUIElement *field = app.alerts.textFields.firstMatch;
    XCTAssertTrue([field waitForExistenceWithTimeout:8]);
    [field typeText:@"Tint297"];
    [self press:app named:@"OK" chinese:@"好"];
    XCTAssertTrue([space waitForExistenceWithTimeout:8]);
    @try {
        XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:8]);
        [self editTheme:app];
        [self capture:@"Theme editor"];
        [self press:app named:@"Theme preset 7" chinese:@"主题预设 7"];
        [self press:app named:@"Dark" chinese:@"深色"];
        [self press:app named:@"Done" chinese:@"完成"];
        XCTAssertTrue([[self startSearch:app] waitForExistenceWithTimeout:8]);
        [self expectSurface:app dark:YES];
        [self expectSurface:[self startSearch:app] dark:YES];
        [self capture:@"Dark space"];
        [[self dockItem:app named:@"Personal"] tap];
        [self capture:@"Original space"];
        [[self dockItem:app named:@"Tint297"] tap];
        [self expectSurface:app dark:YES];
        [self expectSurface:[self startSearch:app] dark:YES];
        [self capture:@"Returned space"];
        [app.buttons[@"Hide Sidebar"] tap];
        XCTAssertTrue([app.buttons[@"Show Sidebar"] waitForExistenceWithTimeout:8]);
        [self capture:@"Hidden sidebar"];
        [app.buttons[@"Show Sidebar"] tap];
        XCTAssertTrue([app.buttons[@"Hide Sidebar"] waitForExistenceWithTimeout:8]);
        [self editTheme:app];
        [self press:app named:@"Light" chinese:@"浅色"];
        [self press:app named:@"Done" chinese:@"完成"];
        [self expectSurface:app dark:NO];
        [self expectSurface:[self startSearch:app] dark:NO];
        [self capture:@"Light space"];
        [self editTheme:app];
        [self press:app named:@"Reset" chinese:@"重置"];
        [self capture:@"Reset space"];
    } @finally {
        [[app coordinateWithNormalizedOffset:CGVectorMake(.9,.25)] tap];
        if (space.exists) {
            [[self dockItem:app named:@"Tint297"] tap];
            // Require the active heading as well as the dock item before deletion.
            XCTAssertGreaterThanOrEqual([app.buttons matchingIdentifier:@"Tint297"].count, 2);
            [self press:app named:@"Space Actions" chinese:@"空间操作"];
            [self press:app named:@"Delete Space…" chinese:@"删除空间…"];
            [self press:app named:@"Delete Space" chinese:@"删除空间"];
            XCTAssertTrue([space waitForNonExistenceWithTimeout:8]);
        }
    }
}
- (BOOL)hasSpaceHeading:(XCUIApplication *)app named:(NSString *)name {
    for (XCUIElement *button in [app.buttons matchingIdentifier:name].allElementsBoundByIndex) {
        if (CGRectGetMidY(button.frame) < CGRectGetMidY(app.frame) && button.hittable) return YES;
    }
    return NO;
}
- (void)testSpaceOverflow {
    XCUIApplication *app = [self openPreview];
    XCTAssertTrue([self hasSpaceHeading:app named:@"Personal"]);
    NSArray *names = @[@"DotA298", @"DotB298", @"DotC298", @"DotD298", @"DotE298"];
    for (NSString *name in names) XCTAssertFalse(app.buttons[name].firstMatch.exists);
    XCUIElement *library = [self button:app named:@"Library" chinese:@"资料库"];
    XCUIElement *create = [self button:app named:@"Actions" chinese:@"操作"];
    CGRect left = library.frame, right = create.frame;
    for (NSString *name in names) {
        [self menu:app choose:@"New Space" chinese:@"新建空间"];
        XCUIElement *field = app.alerts.textFields.firstMatch;
        XCTAssertTrue([field waitForExistenceWithTimeout:8]);
        [field typeText:name];
        [self press:app named:@"OK" chinese:@"好"];
        XCTAssertTrue([app.buttons[name].firstMatch waitForExistenceWithTimeout:8]);
        XCTAssertTrue([self hasSpaceHeading:app named:name]);
    }
    [self capture:@"Overflow last"];
    XCUIElement *last = [self dockItem:app named:names.lastObject];
    NSLog(@"Space strip %@ — %@, last %@", NSStringFromCGRect(left), NSStringFromCGRect(right), NSStringFromCGRect(last.frame));
    XCTAssertGreaterThanOrEqual(CGRectGetWidth(last.frame), 44);
    CGFloat center = (CGRectGetMidX(left) + CGRectGetMidX(right)) / 2;
    XCTAssertEqualWithAccuracy(CGRectGetMidX(last.frame), center + 44, 1);
    XCTAssertLessThanOrEqual(CGRectGetMaxX(last.frame), CGRectGetMinX(right));
    XCTAssertTrue(last.hittable);
    XCUICoordinate *origin = [app coordinateWithNormalizedOffset:CGVectorMake(0, 0)];
    // Start inside the strip, not in the gutter between the strip and a side action.
    CGFloat reach = CGRectGetMidX(last.frame) - center + CGRectGetWidth(last.frame) / 2 - 5;
    XCUICoordinate *a = [origin coordinateWithOffset:CGVectorMake(center - reach, CGRectGetMidY(left))];
    XCUICoordinate *b = [origin coordinateWithOffset:CGVectorMake(center + reach, CGRectGetMidY(right))];
    [a pressForDuration:0.05 thenDragToCoordinate:b];
    [NSThread sleepForTimeInterval:0.6];
    XCTAssertTrue([self hasSpaceHeading:app named:names.lastObject]);
    XCUIElement *first = [self dockItem:app named:@"Personal"];
    XCTAssertEqualWithAccuracy(CGRectGetMidX(first.frame), center - 44, 1);
    XCTAssertGreaterThanOrEqual(CGRectGetMinX(first.frame), CGRectGetMaxX(left));
    XCTAssertLessThanOrEqual(CGRectGetMaxX(first.frame), CGRectGetMinX(right));
    [first tap];
    XCTAssertTrue([self hasSpaceHeading:app named:@"Personal"]);
    [self capture:@"Overflow first"];
    [b pressForDuration:0.05 thenDragToCoordinate:a];
    [NSThread sleepForTimeInterval:0.6];
    XCTAssertTrue([self hasSpaceHeading:app named:@"Personal"]);
    last = [self dockItem:app named:names.lastObject];
    XCTAssertLessThanOrEqual(CGRectGetMaxX(last.frame), CGRectGetMinX(right));
    [last tap];
    XCTAssertTrue(CGRectEqualToRect(left, library.frame) && library.hittable);
    XCTAssertTrue(CGRectEqualToRect(right, create.frame) && create.hittable);
    for (NSString *name in names.reverseObjectEnumerator) {
        XCTAssertTrue([self hasSpaceHeading:app named:name]);
        [self press:app named:@"Space Actions" chinese:@"空间操作"];
        [self press:app named:@"Delete Space…" chinese:@"删除空间…"];
        [self press:app named:@"Delete Space" chinese:@"删除空间"];
        XCTAssertTrue([app.buttons[name].firstMatch waitForNonExistenceWithTimeout:8]);
    }
    XCTAssertTrue([self hasSpaceHeading:app named:@"Personal"]);
    // The native start surface does not expose a WebView.
    XCTAssertTrue([self startSearch:app].hittable);
    XCTAssertEqualWithAccuracy([self dockX:app named:@"Personal"], (CGRectGetMidX(left) + CGRectGetMidX(right)) / 2, 1);
}

- (void)testSpaces {
    XCUIApplication *app = [self openPreview];
    XCUIElement *personal = app.buttons[@"Personal"].firstMatch;
    XCUIElement *space = app.buttons[@"Work284"].firstMatch;
    XCTAssertTrue(personal.exists && !space.exists, @"Use only an empty single-space preview");
    [self navigate:app to:@"example.com"];
    XCUIElement *original = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([original waitForExistenceWithTimeout:25]);
    [self menu:app choose:@"New Space" chinese:@"新建空间"];
    XCUIElement *field = app.alerts.textFields.firstMatch;
    XCTAssertTrue([field waitForExistenceWithTimeout:8]);
    [field typeText:@"Work284"];
    [self press:app named:@"OK" chinese:@"好"];
    XCTAssertTrue([space waitForExistenceWithTimeout:8]);
    XCTAssertTrue([original waitForNonExistenceWithTimeout:8]);
    XCTAssertGreaterThan([self dockX:app named:@"Work284"], [self dockX:app named:@"Personal"]);
    [self capture:@"New space"];
    [self press:app named:@"New Tab" chinese:@"新标签页"];
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCUIElement *work = app.buttons[@"Example Domains"].firstMatch;
    XCTAssertTrue([work waitForExistenceWithTimeout:25]);
    [self press:app named:@"Space Actions" chinese:@"空间操作"];
    [self press:app named:@"Move to" chinese:@"移到"];
    [self capture:@"Space order"];
    XCUIElement *slot = [app.buttons matchingIdentifier:@"Personal"].allElementsBoundByIndex.lastObject;
    XCTAssertLessThan(CGRectGetMidY(slot.frame), app.frame.size.height * .9);
    [slot tap];
    XCTAssertLessThan([self dockX:app named:@"Work284"], [self dockX:app named:@"Personal"]);
    [self capture:@"Moved space"];
    [[self dockItem:app named:@"Personal"] tap];
    XCTAssertTrue([original waitForExistenceWithTimeout:10]);
    XCTAssertFalse(work.exists);
    [[self dockItem:app named:@"Work284"] tap];
    XCTAssertTrue([work waitForExistenceWithTimeout:10]);
    XCTAssertFalse(original.exists);
    [self press:app named:@"Space Actions" chinese:@"空间操作"];
    [self press:app named:@"Delete Space…" chinese:@"删除空间…"];
    [self press:app named:@"Delete Space" chinese:@"删除空间"];
    XCTAssertTrue([space waitForNonExistenceWithTimeout:10]);
    XCTAssertTrue([original waitForExistenceWithTimeout:10]);
}

// If the simulator loses a Command modifier, the resulting plain letter
// must not be treated as a shortcut. Check this on a separate cold launch.
- (void)testColdPlainLetter {
    XCUIApplication *app = [self openPreview];
    XCUIElement *search = [self startSearch:app];
    XCTAssertTrue(search.hittable);
    [app typeKey:@"l" modifierFlags:0];
    XCTAssertTrue(search.hittable);
    XCTAssertFalse(app.keyboards.firstMatch.exists);
    [search tap];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:10]);
    [app typeText:@"link334"];
    XCTAssertEqualObjects(app.textViews.firstMatch.value, @"link334");
}

#if AGC_TEST_COLD_COMMAND
// Measure a single synthesized key on each fresh launch, without typing
// first. A tap after a miss is a separate control, not a command retry.
- (void)testColdCommand {
    NSUInteger successes = 0;
    for (NSUInteger i = 0; i < AGC_TEST_COLD_COMMAND; ++i) {
        XCUIApplication *app = [self openPreview];
        XCUIElement *search = [self startSearch:app];
        XCUIElement *keyboard = app.keyboards.firstMatch;
        XCTAssertFalse(keyboard.exists);
        XCTAssertTrue(search.hittable);
        [app typeKey:@"l" modifierFlags:XCUIKeyModifierCommand];
        BOOL shown = [keyboard waitForExistenceWithTimeout:10];
        BOOL start = search.exists;
        NSLog(@"Cold command %lu keyboard=%d start=%d", (unsigned long)i + 1, shown, start);
        if (shown && !start) {
            ++successes;
            if (successes == 1) [self capture:@"Cold command"];
        } else {
            [self capture:@"Cold miss"];
            if (!shown && start) {
                [search tap];
                XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
                XCTAssertTrue([search waitForNonExistenceWithTimeout:5]);
                [self capture:@"Touch control"];
            }
        }
        // The host itself can appear as a text view even without an editor.
        // Verify actual entry rather than counting accessibility elements.
        [app typeText:@"example.com"];
        XCTAssertEqualObjects(app.textViews.firstMatch.value, @"example.com");
        [app typeText:@"\n"];
        XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:8]);
        XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
            [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
        XCTAssertTrue([body waitForExistenceWithTimeout:25]);
        if (shown && !start && successes == 1) [self capture:@"Cold command submitted"];
        [app terminate];
        XCTAssertTrue([app waitForState:XCUIApplicationStateNotRunning timeout:10]);
    }
    XCTAssertEqual(successes, (NSUInteger)AGC_TEST_COLD_COMMAND);
}
#endif

- (void)testSettingsShortcut {
    XCUIApplication *app = [self openPreview];
    XCUIElement *more = [self button:app named:@"More" chinese:@"更多"];
    XCTAssertTrue([more waitForExistenceWithTimeout:10]);
    [app typeKey:@"," modifierFlags:XCUIKeyModifierCommand];
    XCUIElement *engine = [self button:app named:@"Search Engine" chinese:@"搜索引擎"];
    XCTAssertTrue([engine waitForExistenceWithTimeout:8]);
    [self capture:@"Settings shortcut"];
    [self press:app named:@"Done" chinese:@"完成"];
    XCTAssertTrue([engine waitForNonExistenceWithTimeout:8]);
}
- (void)testPadCommands {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *title = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([title waitForExistenceWithTimeout:25]);
    // The permanent New Tab button cannot identify a draft or selection.
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    void (^expectHost)(NSString *) = ^(NSString *host) {
        [self expectationForPredicate:[NSPredicate predicateWithFormat:@"value == %@", host]
                   evaluatedWithObject:address handler:nil];
        [self waitForExpectationsWithTimeout:10 handler:nil];
    };
    [app typeKey:@"t" modifierFlags:XCUIKeyModifierCommand];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:10]);
    [self navigate:app to:@"example.org"];
    expectHost(@"example.org");
    [app typeKey:@"1" modifierFlags:XCUIKeyModifierCommand];
    expectHost(@"example.com");
    XCTAssertTrue(app.webViews.staticTexts.firstMatch.exists);
    [self capture:@"First tab shortcut"];
    [app typeKey:@"9" modifierFlags:XCUIKeyModifierCommand];
    expectHost(@"example.org");
    [app typeKey:@"w" modifierFlags:XCUIKeyModifierCommand];
    expectHost(@"example.com");
    [app typeKey:@"t" modifierFlags:XCUIKeyModifierCommand | XCUIKeyModifierShift];
    expectHost(@"example.org");
    [self capture:@"Reopened by shortcut"];
    [app typeKey:@"n" modifierFlags:XCUIKeyModifierCommand | XCUIKeyModifierShift];
    XCUIElement *close = [self button:app named:@"Close Private Tabs" chinese:@"关闭无痕标签页"];
    XCTAssertTrue([close waitForExistenceWithTimeout:10]);
    [self capture:@"Private shortcut"];
    [close tap];
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:8]);
    [app typeKey:@"y" modifierFlags:XCUIKeyModifierCommand];
    [self press:app named:@"History" chinese:@"历史记录"];
    [self capture:@"History shortcut"];
}
- (void)testCommandKeys {
    XCUIApplication *app = [self openPreview];
    [self press:app named:@"Address" chinese:@"地址"];
    XCUIElement *keyboard = app.keyboards.firstMatch;
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
    // A synthesized plain key can dismiss the software keyboard. Submit through text input;
    // testAddressAfterHome independently requires the actual on-screen Go button.
    [app typeKey:@"e" modifierFlags:0];
    [app typeText:@"xample.com"];
    XCTAssertEqualObjects(app.textViews.firstMatch.value, @"example.com");
    [app typeText:@"\n"];
    XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:8]);
    XCUIElement *title = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([title waitForExistenceWithTimeout:25]);
    [app typeKey:@"l" modifierFlags:XCUIKeyModifierCommand];
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:10]);
    XCTAssertTrue([app.textViews.firstMatch.value containsString:@"example.com"]);
    [self capture:@"Command L"];
    [app typeText:@"\n"];
    XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:8]);
    [app typeKey:@"t" modifierFlags:XCUIKeyModifierCommand];
    XCUIElement *draft = [self button:app named:@"Address Search Panel" chinese:@"地址搜索面板"];
    XCTAssertTrue([draft waitForExistenceWithTimeout:10]);
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:8]);
    [self capture:@"Command T"];
    [app typeKey:@"w" modifierFlags:XCUIKeyModifierCommand];
    XCTAssertTrue([draft waitForNonExistenceWithTimeout:10]);
    XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:8]);
    XCTAssertTrue([title waitForExistenceWithTimeout:8]);
    XCTAssertEqualObjects([self button:app named:@"Address" chinese:@"地址"].value, @"example.com");
    XCTAssertTrue(app.webViews.staticTexts.firstMatch.exists);
    [self capture:@"Command W kept page"];
    [app typeKey:@"f" modifierFlags:XCUIKeyModifierCommand];
    XCUIElement *close = [self button:app named:@"Close Find" chinese:@"关闭查找"];
    XCTAssertTrue([close waitForExistenceWithTimeout:8]);
    [self capture:@"Command F"];
    [close tap];
    // A visible title alone cannot prove that Command-R issued a fresh navigation.
    [self press:app named:@"Library" chinese:@"资料库"];
    [self press:app named:@"History" chinese:@"历史记录"];
    XCTAssertTrue([title waitForExistenceWithTimeout:8]);
    [self press:app named:@"Actions" chinese:@"操作"];
    [self press:app named:@"Remove from History" chinese:@"从历史记录中移除"];
    XCTAssertTrue([title waitForNonExistenceWithTimeout:8]);
    [self press:app named:@"Back" chinese:@"后退"];
    XCTAssertTrue([title waitForExistenceWithTimeout:8]);
    [app typeKey:@"r" modifierFlags:XCUIKeyModifierCommand];
    [self press:app named:@"Library" chinese:@"资料库"];
    [self press:app named:@"History" chinese:@"历史记录"];
    XCTAssertTrue([title waitForExistenceWithTimeout:12]);
    [self capture:@"Command R visit"];
}

- (void)testPublicDocuments {
    XCUIApplication *app = [self openPreview];
    NSArray *sites = @[
        @[@"docs.python.org/3/tutorial/", @"The Python Tutorial", @"Python"],
        @[@"www.php.net/manual/en/index.php", @"Preface", @"PHP"],
        @[@"developer.mozilla.org/en-US/docs/Web/HTML", @"HTML", @"HyperText Markup Language"],
        @[@"github.com/owner888/myphp", @"myphp", @"myphp"],
    ];
    for (NSArray *site in sites) {
        [self navigate:app to:site[0]];
        XCUIElement *tab = [app.buttons matchingPredicate:
            [NSPredicate predicateWithFormat:@"label CONTAINS[c] %@", site[1]]].firstMatch;
        XCTAssertTrue([tab waitForExistenceWithTimeout:35], @"No tab for %@",site[0]);
        XCUIElement *content = [[app.webViews descendantsMatchingType:XCUIElementTypeAny] matchingPredicate:
            [NSPredicate predicateWithFormat:@"label CONTAINS[c] %@", site[2]]].firstMatch;
        XCTAssertTrue([content waitForExistenceWithTimeout:20], @"No page text for %@", site[0]);
        [self capture:site[1]];
        [self press:app named:@"New Tab" chinese:@"新标签页"];
    }
}
- (void)testPublicForm {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"www.selenium.dev/selenium/web/web-form.html"];
    XCUIElement *field = app.webViews.textFields.firstMatch;
    XCTAssertTrue([field waitForExistenceWithTimeout:25]);
    [field tap];
    [field typeText:@"agc286"];
    [self expectationForPredicate:[NSPredicate predicateWithFormat:@"value == %@", @"agc286"]
             evaluatedWithObject:field handler:nil];
    [self waitForExpectationsWithTimeout:6 handler:nil];
    [self capture:@"Web form"];
    [app.webViews.buttons[@"Submit"].firstMatch tap];
    XCTAssertTrue([app.webViews.staticTexts[@"Received!"].firstMatch waitForExistenceWithTimeout:25]);
    XCTAssertTrue([app.buttons[@"Web form - target page"].firstMatch waitForExistenceWithTimeout:8]);
    [self capture:@"GET received"];
    [self press:app named:@"Back" chinese:@"后退"];
    XCTAssertTrue([field waitForExistenceWithTimeout:12]);
}

// The sidebar is virtualized and New Tab opens a draft. Alternate hosts so
// accepting the previous selection cannot masquerade as a committed tab.
- (void)expectTabHost:(NSString *)host app:(XCUIApplication *)app {
    XCUIElement *address = [self button:app named:@"Address" chinese:@"地址"];
    [self expectationForPredicate:[NSPredicate predicateWithFormat:@"value == %@", host]
               evaluatedWithObject:address handler:nil];
    [self waitForExpectationsWithTimeout:12 handler:nil];
}
- (void)commitDraft:(NSUInteger)index app:(XCUIApplication *)app {
    NSString *host = index % 2 ? @"example.org" : @"example.com";
    XCUIElement *keyboard = app.keyboards.firstMatch;
    XCTAssertTrue([keyboard waitForExistenceWithTimeout:8]);
    [app typeText:[NSString stringWithFormat:@"%@/#%lu\n",host,(unsigned long)index]];
    XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:8]);
    [self expectTabHost:host app:app];
}
- (void)expectTabCount:(NSString *)count app:(XCUIApplication *)app {
    // Count in the overview header, not the virtualized sidebar or the set of mounted pages.
    [self menu:app choose:@"Switch Tab" chinese:@"切换标签页"];
    XCTAssertTrue([app.staticTexts[count].firstMatch waitForExistenceWithTimeout:8]);
    [self capture:[@"Workspace count " stringByAppendingString:count]];
    [self press:app named:@"Done" chinese:@"完成"];
    XCTAssertTrue([app.staticTexts[count].firstMatch waitForNonExistenceWithTimeout:8]);
}
#if AGC_TEST_LAUNCH
// Run preparation and cleanup separately, only in a disposable regular workspace.
- (void)testPrepareLaunch {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:25]);
    for (NSUInteger i = 1; i < 48; ++i) {
        [app typeKey:@"t" modifierFlags:XCUIKeyModifierCommand];
        [self commitDraft:i app:app];
    }
    [self expectTabCount:@"48" app:app];
    [self toggleRestore:app from:NO];
    [self backgroundAndRelaunch:app];
    [self expectTabHost:@"example.org" app:app];
    [self expectTabCount:@"48" app:app];
}
- (void)testFinishLaunch {
    XCUIApplication *app = [[XCUIApplication alloc] initWithBundleIdentifier:BrowserBundleID];
    [app launch];
    [self expectTabHost:@"example.org" app:app];
    [self expectTabCount:@"48" app:app];
    [self toggleRestore:app from:YES];
    [self backgroundAndRelaunch:app];
    XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:10]);
    XCTAssertEqual(app.webViews.count, 0);
}
- (void)testEmptyLaunch {
    [self measureLaunchRestoring:NO];
}
- (void)testRestoredLaunch {
    [self measureLaunchRestoring:YES];
}
- (void)measureLaunchRestoring:(BOOL)restore {
    self.continueAfterFailure = NO;
    XCUIApplication *app = [[XCUIApplication alloc] initWithBundleIdentifier:BrowserBundleID];
    XCTMeasureOptions *options = [XCTMeasureOptions defaultOptions];
    options.iterationCount = AGC_TEST_LAUNCH;
    XCTApplicationLaunchMetric *metric = [[XCTApplicationLaunchMetric alloc] initWithWaitUntilResponsive:YES];
    [self measureWithMetrics:@[metric] options:options block:^{
        [app launch];
    }];
    if (restore) {
        [self expectTabHost:@"example.org" app:app];
        [self expectTabCount:@"48" app:app];
    } else {
        XCTAssertTrue([app.keyboards.firstMatch waitForExistenceWithTimeout:10]);
        XCTAssertEqual(app.webViews.count, 0);
        [app typeText:@"example.com"];
        XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
            [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
        NSTimeInterval start = NSProcessInfo.processInfo.systemUptime;
        [app typeText:@"\n"];
        XCTAssertTrue([body waitForExistenceWithTimeout:25]);
        NSLog(@"First HTTPS body after Return: %.3f s", NSProcessInfo.processInfo.systemUptime - start);
    }
}
#endif
- (void)testFullWorkspace {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    XCUIElement *add = [self startSearch:app];
    for (NSUInteger i = 1; i < 48; ++i) {
        [app typeKey:@"t" modifierFlags:XCUIKeyModifierCommand];
        [self commitDraft:i app:app];
    }
    XCTAssertFalse(add.enabled);
    [self expectTabCount:@"48" app:app];
    [app typeKey:@"t" modifierFlags:XCUIKeyModifierCommand];
    [self expectTabCount:@"48" app:app];
    [app typeKey:@"w" modifierFlags:XCUIKeyModifierCommand];
    [self expectTabHost:@"example.com" app:app];
    [self expectTabCount:@"47" app:app];
    XCTAssertTrue(add.enabled);
    [app typeKey:@"t" modifierFlags:XCUIKeyModifierCommand];
    [self commitDraft:47 app:app];
    [self expectTabCount:@"48" app:app];
    [XCUIDevice.sharedDevice pressButton:XCUIDeviceButtonHome];
    XCTAssertTrue([app waitForState:XCUIApplicationStateRunningBackground timeout:10] ||
                  app.state == XCUIApplicationStateRunningBackgroundSuspended);
    [app activate];
    XCTAssertTrue([app waitForState:XCUIApplicationStateRunningForeground timeout:10]);
    [self expectTabHost:@"example.org" app:app];
    [app typeKey:@"1" modifierFlags:XCUIKeyModifierCommand];
    [self expectTabHost:@"example.com" app:app];
    XCTAssertTrue([body waitForExistenceWithTimeout:20]);
    [self capture:@"First page at capacity"];
    [app typeKey:@"9" modifierFlags:XCUIKeyModifierCommand];
    [self expectTabHost:@"example.org" app:app];
    [self capture:@"Last page at capacity"];
}

- (void)testBeyondTwelve {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *original = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([original waitForExistenceWithTimeout:25]);
    XCUIElement *add = [self startSearch:app];
    for (NSUInteger i = 1; i < 15; ++i) {
        XCTAssertTrue(add.enabled);
        [add tap];
        [self commitDraft:i app:app];
    }
    [self expectTabCount:@"15" app:app];
    [self capture:@"Fifteen tabs"];
    [app typeKey:@"2" modifierFlags:XCUIKeyModifierCommand];
    [self expectTabHost:@"example.org" app:app];
    [app typeKey:@"1" modifierFlags:XCUIKeyModifierCommand];
    [self expectTabHost:@"example.com" app:app];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:20]);
    [app typeKey:@"2" modifierFlags:XCUIKeyModifierCommand];
    [self expectTabHost:@"example.org" app:app];
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    XCTAssertTrue([app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch waitForExistenceWithTimeout:25]);
    [self capture:@"Resumed second tab"];
}

#if AGC_TEST_TAB_ACTIONS
// Each method starts its own process and returns to the same second page after every sample.
- (void)measureTabAction:(void (^)(XCUIApplication *))action {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    [self expectTabHost:@"example.com" app:app];
    [self press:app named:@"New Tab" chinese:@"新标签页"];
    [self commitDraft:1 app:app];
    [self expectTabCount:@"2" app:app];
    XCTMeasureOptions *options = [XCTMeasureOptions defaultOptions];
    options.iterationCount = AGC_TEST_TAB_ACTIONS;
    [self measureWithMetrics:@[[[XCTMemoryMetric alloc] initWithApplication:app]] options:options block:^{
        action(app);
        [self expectTabHost:@"example.org" app:app];
    }];
    [self expectTabCount:@"2" app:app];
}
// Use the same keyboard and text as AddClose but cancel before Return creates a page.
- (void)measureCancelledDraft:(BOOL)typeAddress {
    [self measureTabAction:^(XCUIApplication *app) {
        [self press:app named:@"New Tab" chinese:@"新标签页"];
        XCUIElement *keyboard = app.keyboards.firstMatch;
        XCUIElement *panel = [self button:app named:@"Address Search Panel" chinese:@"地址搜索面板"];
        XCTAssertTrue([keyboard waitForExistenceWithTimeout:8]);
        XCTAssertTrue([panel waitForExistenceWithTimeout:8]);
        if (typeAddress) [app typeText:@"example.com/#2"];
        [[app coordinateWithNormalizedOffset:CGVectorMake(.95, .24)] tap];
        XCTAssertTrue([panel waitForNonExistenceWithTimeout:8]);
        XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:8]);
    }];
}
- (void)testTabEmptyDraftMemory {
    [self measureCancelledDraft:NO];
}
- (void)testTabTypedDraftMemory {
    [self measureCancelledDraft:YES];
}
- (void)testTabAddCloseMemory {
    [self measureTabAction:^(XCUIApplication *app) {
        [self press:app named:@"New Tab" chinese:@"新标签页"];
        [self commitDraft:2 app:app];
        [self press:app named:@"Close Tab" chinese:@"关闭标签页"];
    }];
}
- (void)testTabSwitchMemory {
    [self measureTabAction:^(XCUIApplication *app) {
        [app typeKey:@"1" modifierFlags:XCUIKeyModifierCommand];
        [self expectTabHost:@"example.com" app:app];
        [app typeKey:@"2" modifierFlags:XCUIKeyModifierCommand];
    }];
}
- (void)testTabBackgroundMemory {
    [self measureTabAction:^(XCUIApplication *app) {
        [XCUIDevice.sharedDevice pressButton:XCUIDeviceButtonHome];
        XCTAssertTrue([app waitForState:XCUIApplicationStateRunningBackground timeout:10] ||
                      app.state == XCUIApplicationStateRunningBackgroundSuspended);
        [app activate];
        XCTAssertTrue([app waitForState:XCUIApplicationStateRunningForeground timeout:10]);
    }];
}
- (void)testTabOverviewMemory {
    [self measureTabAction:^(XCUIApplication *app) {
        [self menu:app choose:@"Switch Tab" chinese:@"切换标签页"];
        XCUIElement *count = app.staticTexts[@"2"].firstMatch;
        XCTAssertTrue([count waitForExistenceWithTimeout:8]);
        [self press:app named:@"Done" chinese:@"完成"];
        XCTAssertTrue([count waitForNonExistenceWithTimeout:8]);
    }];
}
#endif

#if AGC_TEST_TAB_CYCLES
- (void)testTabCycles {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    XCUIElement *add = [self button:app named:@"New Tab" chinese:@"新标签页"];
    XCUIElement *close = [self button:app named:@"Close Tab" chinese:@"关闭标签页"];
    [self expectTabHost:@"example.com" app:app];
    XCTMeasureOptions *options = [XCTMeasureOptions defaultOptions];
    options.iterationCount = AGC_TEST_TAB_CYCLES;
    __block NSInteger cycles = 0;
    [self measureWithMetrics:@[[[XCTMemoryMetric alloc] initWithApplication:app]] options:options block:^{
        XCTAssertTrue(body.exists);
        for (NSUInteger i = 1; i < 12; i++) {
            XCTAssertTrue(add.enabled);
            [add tap];
            [self commitDraft:i app:app];
        }
        [self expectTabCount:@"12" app:app];
        XCTAssertTrue(add.exists && add.enabled);
        if (!cycles) [self capture:@"Twelve tabs"];
        [XCUIDevice.sharedDevice pressButton:XCUIDeviceButtonHome];
        XCTAssertTrue([app waitForState:XCUIApplicationStateRunningBackground timeout:10] ||
                      app.state == XCUIApplicationStateRunningBackgroundSuspended);
        [app activate];
        XCTAssertTrue([app waitForState:XCUIApplicationStateRunningForeground timeout:10]);
        [self expectTabHost:@"example.org" app:app];
        [self expectTabCount:@"12" app:app];
        for (NSUInteger i = 1; i < 12; i++) {
            XCTAssertTrue(close.hittable);
            [close tap];
            [self expectTabHost:i % 2 ? @"example.com" : @"example.org" app:app];
        }
        [self expectTabCount:@"1" app:app];
        XCTAssertTrue([body waitForExistenceWithTimeout:15]);
        XCTAssertTrue(add.enabled);
        ++cycles;
        NSLog(@"Tab cycle %ld returned to the original document", (long)cycles);
    }];
    XCTAssertGreaterThanOrEqual(cycles, AGC_TEST_TAB_CYCLES);
    [self capture:@"Tab cycle survivor"];
}
#endif

#if AGC_TEST_NEW_TAB_APPEARANCE
- (void)testNewTabAppearance {
    XCUIApplication *app = [self openPreview];
    [self expectSurface:app dark:AGC_TEST_NEW_TAB_APPEARANCE == 2];
    [self capture:@"Start appearance"];
}
#endif
// The lower trailing quadrant samples ink-free fill on either the
// workspace or its native command button, after UIKit updates traits.
- (void)expectSurface:(XCUIElement *)page dark:(BOOL)dark {
    NSPredicate *painted = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *view, NSDictionary *bindings) {
        UIImage *image = view.screenshot.image;
        CGImageRef source = image.CGImage;
        if (!source) return NO;
        size_t w = CGImageGetWidth(source), h = CGImageGetHeight(source);
        CGImageRef patch = CGImageCreateWithImageInRect(source, CGRectMake(w * 3 / 4, h * 3 / 4, 1, 1));
        if (!patch) return NO;
        uint8_t rgba[4] = {};
        CGColorSpaceRef space = CGColorSpaceCreateWithName(kCGColorSpaceSRGB);
        CGContextRef ctx = CGBitmapContextCreate(rgba, 1, 1, 8, 4, space, kCGImageAlphaPremultipliedLast);
        CGColorSpaceRelease(space);
        if (ctx) {
            CGContextDrawImage(ctx, CGRectMake(0, 0, 1, 1), patch);
            CGContextRelease(ctx);
        }
        CGImageRelease(patch);
        NSLog(@"New Tab canvas: %d %d %d %d", rgba[0], rgba[1], rgba[2], rgba[3]);
        return rgba[3] == 255 && (dark ? MAX(MAX(rgba[0], rgba[1]), rgba[2]) < 112
                                      : MIN(MIN(rgba[0], rgba[1]), rgba[2]) > 152);
    }];
    [self expectationForPredicate:painted evaluatedWithObject:page handler:nil];
    [self waitForExpectationsWithTimeout:8 handler:nil];
}

#if AGC_TEST_WINDOW_RESIZE
- (void)resize:(XCUIElement *)window by:(CGFloat)delta {
    XCUICoordinate *handle = [[window coordinateWithNormalizedOffset:CGVectorMake(1,1)]
                              coordinateWithOffset:CGVectorMake(-9,-9)];
    [handle pressForDuration:0.2 thenDragToCoordinate:
        [handle coordinateWithOffset:CGVectorMake(delta, delta < 0 ? -310 : 310)]];
}
- (void)setShort:(BOOL)shortWindow window:(XCUIElement *)window {
    XCUICoordinate *handle = [[window coordinateWithNormalizedOffset:CGVectorMake(1,1)]
                              coordinateWithOffset:CGVectorMake(-9,-9)];
    CGVector offset = shortWindow ? CGVectorMake(-96,(486 - window.frame.size.height) / 2) : CGVectorMake(300,560);
    [handle pressForDuration:0.2 thenDragToCoordinate:[handle coordinateWithOffset:offset]];
    // The system may return from the drag while the window still reports
    // its previous geometry and WebKit has withdrawn its accessibility tree.
    NSPredicate *resized = [NSPredicate predicateWithBlock:^BOOL(XCUIElement *w, NSDictionary *bindings) {
        return shortWindow ? (w.frame.size.height > 555 && w.frame.size.height < 710) : w.frame.size.height > 1300;
    }];
    [self expectationForPredicate:resized evaluatedWithObject:window handler:nil];
    [self waitForExpectationsWithTimeout:10 handler:nil];
}
- (void)testTabScroll {
    XCUIApplication *app = [self openPreview];
    if (app.windows.firstMatch.frame.size.height < 1300) [self setShort:NO window:app.windows.firstMatch];
    [self navigate:app to:@"example.com"];
    XCUIElement *original = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([original waitForExistenceWithTimeout:25]);
    XCUIElement *add = [self button:app named:@"New Tab" chinese:@"新标签页"];
    for (NSUInteger i = 1; i < 12; ++i) [add tap];
    XCTAssertTrue(add.enabled);
    XCUIElement *window = app.windows.firstMatch;
    CGRect full = window.frame;
    @try {
        [self setShort:YES window:window];
        NSLog(@"Short window %@ -> %@", NSStringFromCGRect(full), NSStringFromCGRect(window.frame));
        XCTAssertLessThan(window.frame.size.height, 760);
        XCTAssertTrue(app.buttons[@"Hide Sidebar"].exists);
        XCUIElement *dock = [self button:app named:@"Library" chinese:@"资料库"];
        CGRect fixed = dock.frame;
        [self capture:@"Short list"];
        CGRect first = original.frame;
        NSLog(@"Top %@ dock %@", NSStringFromCGRect(first), NSStringFromCGRect(fixed));
        XCUICoordinate *point = [[dock coordinateWithNormalizedOffset:CGVectorMake(.5,.5)]
                                 coordinateWithOffset:CGVectorMake(64,CGRectGetMidY(first) + 3 * 38 - CGRectGetMidY(fixed))];
        [point pressForDuration:0.05 thenDragToCoordinate:[point coordinateWithOffset:CGVectorMake(0,-130)]
                          withVelocity:220 thenHoldForDuration:0.2];
        [self waitForPan:original from:CGRectGetMidY(first)];
        [self capture:@"Scroll end"];
        NSLog(@"Scrolled top %@ dock %@", NSStringFromCGRect(original.frame), NSStringFromCGRect(dock.frame));
        XCTAssertLessThan(CGRectGetMinY(original.frame), CGRectGetMinY(first) - 80);
        XCTAssertEqualWithAccuracy(CGRectGetMidY(fixed), CGRectGetMidY(dock.frame), 2);
        XCTAssertTrue([self startSearch:app].hittable);
        XCUICoordinate *back = [point coordinateWithOffset:CGVectorMake(0,-130)];
        [back pressForDuration:0.05 thenDragToCoordinate:point];
        // Start in the gap after the third 36 pt row. The split view
        // receives wheel deltas there too, but must not click the lift row.
        XCUICoordinate *gap = [point coordinateWithOffset:CGVectorMake(0,-23)];
        [gap pressForDuration:0.05 thenDragToCoordinate:[gap coordinateWithOffset:CGVectorMake(0,-130)]
                        withVelocity:220 thenHoldForDuration:0.2];
        [self waitForPan:original from:CGRectGetMidY(first)];
        XCTAssertTrue([self startSearch:app].hittable);
        XCTAssertLessThan(CGRectGetMinY(original.frame), CGRectGetMinY(first) - 80);
        [back pressForDuration:0.05 thenDragToCoordinate:point];
        [self capture:@"Scroll start"];
        XCTAssertTrue(original.hittable);
        XCTAssertGreaterThan(CGRectGetMinY(original.frame), CGRectGetMaxY(add.frame) - 1);
        [original tap];
        XCTAssertTrue([app.webViews.firstMatch waitForExistenceWithTimeout:8]);
        XCTAssertFalse([self startSearch:app].exists);
    } @finally {
        [self setShort:NO window:window];
    }
    XCTAssertGreaterThanOrEqual(window.frame.size.height, full.size.height - 2);
}
- (void)testTabEdge {
    XCUIApplication *app = [self openPreview];
    XCUIElement *window = app.windows.firstMatch;
    if (window.frame.size.height < 1300) [self setShort:NO window:window];
    [self navigate:app to:@"example.com"];
    XCUIElement *original = app.buttons[@"Example Domain"].firstMatch;
    XCTAssertTrue([original waitForExistenceWithTimeout:25]);
    XCUIElement *add = [self button:app named:@"New Tab" chinese:@"新标签页"];
    for (NSUInteger i = 1; i < 12; ++i) [add tap];
    XCTAssertTrue(add.enabled);
    @try {
        [self setShort:YES window:window];
        XCUIElement *dock = [self button:app named:@"Library" chinese:@"资料库"];
        CGRect fixed = dock.frame;
        CGFloat initial = CGRectGetMidY(original.frame);
        [self capture:@"Before edge"];
        XCUICoordinate *grip = [original coordinateWithNormalizedOffset:CGVectorMake(.86,.5)];
        CGFloat edge = CGRectGetMinY(fixed) - 16;
        NSLog(@"Edge first %@ dock %@ target %g", NSStringFromCGRect(original.frame), NSStringFromCGRect(fixed), edge);
        [grip pressForDuration:0.12 thenDragToCoordinate:[grip coordinateWithOffset:CGVectorMake(0,edge-initial)]
                    withVelocity:300 thenHoldForDuration:1.5];
        NSLog(@"Edge after %@ add %@ dock %@", NSStringFromCGRect(original.frame), NSStringFromCGRect(add.frame), NSStringFromCGRect(dock.frame));
        XCTAssertTrue([self startSearch:app].hittable);
        XCTAssertEqualWithAccuracy(CGRectGetMinY(dock.frame), CGRectGetMinY(fixed), 2);
        XCTAssertLessThan(CGRectGetMidY(add.frame), initial - 150);
        XCTAssertLessThan(fabs(CGRectGetMidY(original.frame) - edge), 46);
        [self capture:@"After edge"];
        // Reverse at the top edge. Releasing over the header is outside
        // the tab section, so it must not commit a second reorder.
        XCUICoordinate *bottom = [original coordinateWithNormalizedOffset:CGVectorMake(.86,.5)];
        CGFloat top = initial - 88;
        [bottom pressForDuration:0.12 thenDragToCoordinate:[bottom coordinateWithOffset:
            CGVectorMake(0,top-CGRectGetMidY(original.frame))] withVelocity:300 thenHoldForDuration:1.5];
        NSLog(@"Edge return add %@", NSStringFromCGRect(add.frame));
        XCTAssertEqualWithAccuracy(CGRectGetMidY(add.frame), initial - 48, 2);
        XCTAssertTrue([self startSearch:app].hittable);
        [self capture:@"Edge return"];
    } @finally {
        [self setShort:NO window:window];
    }
    NSLog(@"Edge expanded %@ add %@", NSStringFromCGRect(original.frame), NSStringFromCGRect(add.frame));
    [self capture:@"Order expanded"];
    XCTAssertEqualWithAccuracy(CGRectGetMidY(original.frame) - CGRectGetMidY(add.frame), 48 + 11 * 46, 2);
    [original tap];
    XCTAssertTrue([app.webViews.firstMatch waitForExistenceWithTimeout:8]);
}

- (void)testGestureBoundary {
    XCUIApplication *app = [self openPreview];
    if (app.windows.firstMatch.frame.size.height < 1300) [self setShort:NO window:app.windows.firstMatch];
    [self navigate:app to:@"www.iana.org/help/example-domains"];
    NSString *title = @"IANA-managed Reserved Domains";
    XCUIElement *link = app.webViews.links[title].firstMatch;
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    [link tap];
    XCUIElement *row = app.buttons[title].firstMatch;
    XCTAssertTrue([row waitForExistenceWithTimeout:25]);
    XCUIElement *add = [self button:app named:@"New Tab" chinese:@"新标签页"];
    for (NSUInteger i = 1; i < 12; ++i) [add tap];
    [row tap];
    XCUIElement *heading = app.webViews.staticTexts[title].firstMatch;
    XCTAssertTrue([heading waitForExistenceWithTimeout:15]);
    XCUIElement *window = app.windows.firstMatch;
    @try {
        [self setShort:YES window:window];
        XCUIElement *web = app.webViews.firstMatch;
        XCTAssertTrue([app.buttons[@"Hide Sidebar"] waitForExistenceWithTimeout:8]);
        XCTAssertTrue([heading waitForExistenceWithTimeout:10]);
        XCTAssertLessThan(window.frame.size.height, 760);
        [self capture:@"Gesture initial"];
        CGFloat sidebarY = CGRectGetMidY(row.frame);
        CGFloat webY = CGRectGetMidY(heading.frame);
        // The first finger starts in WebKit and lifts in the sidebar.
        XCUICoordinate *pagePoint = [web coordinateWithNormalizedOffset:CGVectorMake(.12,.78)];
        [pagePoint pressForDuration:0.05 thenDragToCoordinate:
            [pagePoint coordinateWithOffset:CGVectorMake(-140,-185)] withVelocity:200 thenHoldForDuration:0.2];
        [self waitForPan:heading from:webY];
        [self capture:@"Page scrolled"];
        CGFloat scrolled = CGRectGetMidY(heading.frame);
        NSLog(@"Boundary web %g -> %g row %g -> %g", webY, scrolled, sidebarY, CGRectGetMidY(row.frame));
        XCTAssertLessThan(scrolled, webY - 60);
        XCTAssertEqualWithAccuracy(CGRectGetMidY(row.frame), sidebarY, 2);
        // The next starts on a row, moves mostly vertically and lifts over WebKit.
        XCUICoordinate *start = [[row coordinateWithNormalizedOffset:CGVectorMake(.72,.5)]
                                 coordinateWithOffset:CGVectorMake(0,38)];
        [start pressForDuration:0.05 thenDragToCoordinate:
            [start coordinateWithOffset:CGVectorMake(115,-170)] withVelocity:200 thenHoldForDuration:0.2];
        [self waitForPan:row from:sidebarY];
        [self capture:@"Sidebar scrolled"];
        NSLog(@"Boundary row %g -> %g web %g -> %g", sidebarY, CGRectGetMidY(row.frame), scrolled, CGRectGetMidY(heading.frame));
        XCTAssertLessThan(CGRectGetMidY(row.frame), sidebarY - 60);
        XCTAssertEqualWithAccuracy(CGRectGetMidY(heading.frame), scrolled, 2);
        XCTAssertFalse([self startSearch:app].exists);
        [self press:app named:@"Back" chinese:@"后退"];
        XCTAssertTrue([link waitForExistenceWithTimeout:15]);
    } @finally {
        [self setShort:NO window:window];
    }
}
- (void)testLibraryResize {
    XCUIApplication *app = [self openPreview];
    XCUIElement *window = app.windows.firstMatch;
    [self press:app named:@"Library" chinese:@"资料库"];
    [self press:app named:@"Spaces" chinese:@"空间"];
    [self capture:@"Wide library"];
    [self resize:window by:-560];
    @try {
        XCTAssertLessThan(window.frame.size.width, 417);
        XCUIElement *back = [self button:app named:@"Back" chinese:@"后退"];
        XCTAssertTrue([back waitForExistenceWithTimeout:5] && back.hittable);
        [self capture:@"Narrow library"];
        [self press:app named:@"History" chinese:@"历史记录"];
        [self capture:@"Narrow history"];
        [back tap];
        XCTAssertTrue([[self button:app named:@"Library" chinese:@"资料库"] waitForExistenceWithTimeout:6]);
    } @finally {
        [self resize:window by:560];
    }
}
- (void)testWindowResize {
    XCUIApplication *app = [self openPreview];
    [self navigate:app to:@"example.com"];
    XCUIElement *body = [app.webViews.staticTexts matchingPredicate:
        [NSPredicate predicateWithFormat:@"label BEGINSWITH 'This domain is for use'"]].firstMatch;
    XCTAssertTrue([body waitForExistenceWithTimeout:25]);
    XCUIElement *window = app.windows.firstMatch;
    CGFloat width = window.frame.size.width;
    [self resize:window by:-560];
    [self capture:@"Smaller window"];
    NSLog(@"Window width %g -> %g", width, window.frame.size.width);
    @try {
        XCTAssertLessThan(window.frame.size.width, width - 200);
        XCTAssertTrue(body.exists);
        XCTAssertFalse(app.buttons[@"Hide Sidebar"].exists);
        XCUIElement *back = [self button:app named:@"Back" chinese:@"返回"];
        XCTAssertTrue([back waitForExistenceWithTimeout:8]);
        // The system control capsule occupies the first row of this floating
        // iPad window. Back used to be tappable at +10 even when obscured.
        XCTAssertGreaterThanOrEqual(CGRectGetMinY(back.frame) - CGRectGetMinY(window.frame), 44.0);
        XCUIElement *more = [self button:app named:@"More" chinese:@"更多"];
        XCTAssertTrue([more waitForExistenceWithTimeout:6]);
        NSLog(@"Stack Back %@ More %@", NSStringFromCGRect(back.frame), NSStringFromCGRect(more.frame));
        XCTAssertGreaterThanOrEqual(back.frame.size.width, 44);
        XCTAssertLessThanOrEqual(CGRectGetMaxX(back.frame), CGRectGetMinX(more.frame));
        [more tap];
        XCUIElement *find = [self button:app named:@"Find in page" chinese:@"在页面中查找"];
        XCTAssertTrue([find waitForExistenceWithTimeout:5]);
        [self capture:@"Page commands"];
        [find tap];
        [self press:app named:@"Close Find" chinese:@"关闭查找"];
        XCTAssertTrue([app.keyboards.firstMatch waitForNonExistenceWithTimeout:8]);
        [back tap];
        XCTAssertTrue([self button:app named:@"Actions" chinese:@"操作"].hittable);
        // Wait for the navigation transition surface to leave the list.
        [NSThread sleepForTimeInterval:0.6];
        [self capture:@"Compact list"];
        XCTAssertTrue([app.buttons[@"Example Domain"].firstMatch waitForExistenceWithTimeout:6]);
        [app.buttons[@"Example Domain"].firstMatch tap];
        XCTAssertTrue([body waitForExistenceWithTimeout:8]);
    } @finally {
        [self resize:window by:560];
    }
    XCTAssertTrue([app.buttons[@"Hide Sidebar"] waitForExistenceWithTimeout:8]);
    XCTAssertTrue(body.exists);
    XCTAssertEqualWithAccuracy(window.frame.size.width, width, 2.0);
    [self capture:@"Expanded window"];
}
#endif
@end
