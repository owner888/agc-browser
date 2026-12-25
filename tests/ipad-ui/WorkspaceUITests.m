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
    XCUIElement *address = [app.buttons matchingPredicate:[NSPredicate predicateWithFormat:@"label IN {'Address','地址'}"]].firstMatch;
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
    [[app.buttons matchingPredicate:[NSPredicate predicateWithFormat:@"label IN {'New Tab','新标签页'}"]].firstMatch tap];
    XCTAssertTrue([intro waitForExistenceWithTimeout:10]);
    [app.buttons[@"Example Domain"].firstMatch tap];
    XCTAssertTrue([body waitForExistenceWithTimeout:10]);
    [[app.buttons matchingPredicate:[NSPredicate predicateWithFormat:@"label IN {'Close Tab','关闭标签页'}"]].firstMatch tap];
    XCTAssertTrue([intro waitForExistenceWithTimeout:10]);
    XCTAssertFalse(app.buttons[@"Example Domain"].exists);
    [self capture:@"After close"];
}
@end
