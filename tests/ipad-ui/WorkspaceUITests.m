#import <XCTest/XCTest.h>
@interface WorkspaceUITests : XCTestCase
@end
@implementation WorkspaceUITests
- (void)capture:(NSString *)name {
    XCTAttachment *shot = [XCTAttachment attachmentWithScreenshot:XCUIScreen.mainScreen.screenshot];
    shot.name = name; shot.lifetime = XCTAttachmentLifetimeKeepAlways; [self addAttachment:shot];
}
- (void)testWorkspace {
    self.continueAfterFailure = NO;
    XCUIDevice *device = XCUIDevice.sharedDevice;
    device.orientation = UIDeviceOrientationPortrait;
    XCUIApplication *app = [[XCUIApplication alloc] initWithBundleIdentifier:@"com.agc.browser.ipad.preview"];
    [app launch];
    XCTAssertTrue([app.webViews.firstMatch waitForExistenceWithTimeout:20]);
    XCUIElement *intro = app.webViews.staticTexts[@"Search or enter an HTTPS address in the address bar."].firstMatch;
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
    [self capture:@"HTTPS"];
    XCUIElement *hide = app.buttons[@"Hide Sidebar"];
    XCUIElement *show = app.buttons[@"Show Sidebar"];
    device.orientation = UIDeviceOrientationLandscapeLeft;
    XCTAssertTrue([hide waitForExistenceWithTimeout:10]);
    XCTAssertGreaterThan(app.frame.size.width, app.frame.size.height);
    XCTAssertTrue(body.exists);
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
    XCUIApplication *app = [[XCUIApplication alloc] initWithBundleIdentifier:@"com.agc.browser.ipad.preview"];
    [app launch];
    XCUIElement *intro = app.webViews.staticTexts[@"Search or enter an HTTPS address in the address bar."].firstMatch;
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
    // Tap the part of the first suggestion that overlaps the native document.
    XCUICoordinate *suggestion = [panel coordinateWithNormalizedOffset:CGVectorMake(.82, .72)];
    XCTAssertTrue(CGRectContainsPoint(app.webViews.firstMatch.frame, suggestion.screenPoint));
    [suggestion tap];
    XCUIElement *link = app.webViews.links[@"IANA-managed Reserved Domains"].firstMatch;
    XCTAssertTrue([link waitForExistenceWithTimeout:25]);
    XCTAssertTrue([keyboard waitForNonExistenceWithTimeout:6]);
    [self capture:@"Document"];
    // The first tap at this link must only dismiss the popover.
    [[self button:app named:@"Actions" chinese:@"操作"] tap];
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
    self.continueAfterFailure = NO;
    XCUIDevice.sharedDevice.orientation = UIDeviceOrientationPortrait;
    XCUIApplication *app = [[XCUIApplication alloc] initWithBundleIdentifier:@"com.agc.browser.ipad.preview"];
    [app launch];
    XCUIElement *intro = app.webViews.staticTexts[@"Search or enter an HTTPS address in the address bar."].firstMatch;
    XCTAssertTrue([intro waitForExistenceWithTimeout:18]);
    [self capture:@"Dock"];
    XCUIElement *actions = [self button:app named:@"Actions" chinese:@"操作"];
    XCTAssertTrue([actions waitForExistenceWithTimeout:6]);
    [actions tap];
    [self capture:@"Actions"];
    XCUIElement *start = [self button:app named:@"Private Browsing" chinese:@"无痕浏览"];
    XCTAssertTrue([start waitForExistenceWithTimeout:6]);
    [[app.webViews.firstMatch coordinateWithNormalizedOffset:CGVectorMake(.35, .35)] tap];
    XCTAssertTrue([start waitForNonExistenceWithTimeout:5]);
    [actions tap];
    XCTAssertTrue([start waitForExistenceWithTimeout:6]);
    [start tap];
    XCUIElement *close = [self button:app named:@"Close Private Tabs" chinese:@"关闭无痕标签页"];
    XCTAssertTrue([close waitForExistenceWithTimeout:10]);
    [self capture:@"Private"];
    [close tap];
    XCTAssertTrue([actions waitForExistenceWithTimeout:10]);
    XCTAssertTrue([intro waitForExistenceWithTimeout:8]);
}
@end
