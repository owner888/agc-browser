// No HTTP server, DNS or real tracker requests. Count dispatch to a private scheme.
#import <WebKit/WebKit.h>
#import <UIKit/UIKit.h>

static void require(BOOL ok, NSString *message) {
    if (!ok) { NSLog(@"FAIL: %@", message); exit(1); }
}
static void until(BOOL (^done)(void)) {
    NSDate *limit = [NSDate dateWithTimeIntervalSinceNow:12];
    while (!done()) {
        require(limit.timeIntervalSinceNow > 0, @"WebKit timeout");
        @autoreleasepool { CFRunLoopRunInMode(kCFRunLoopDefaultMode, .02, true); }
    }
}
@interface Counter : NSObject <WKURLSchemeHandler, WKNavigationDelegate>
@property(nonatomic, strong) NSMutableSet<NSString *> *hosts;
@property(nonatomic) BOOL finished;
@end
@implementation Counter
- (void)webView:(WKWebView *)view startURLSchemeTask:(id<WKURLSchemeTask>)task {
    [self.hosts addObject:task.request.URL.host];
    [task didFailWithError:[NSError errorWithDomain:NSURLErrorDomain code:NSURLErrorResourceUnavailable userInfo:nil]];
}
- (void)webView:(WKWebView *)view stopURLSchemeTask:(id<WKURLSchemeTask>)task {}
- (void)webView:(WKWebView *)view didFinishNavigation:(WKNavigation *)navigation { self.finished = YES; }
@end

int main(int argc, char **argv) { @autoreleasepool {
    require(argc == 2, @"Expected a JSON rules file");
    NSURL *path = [NSURL fileURLWithPath:@(argv[1])];
    NSString *json = [NSString stringWithContentsOfURL:path encoding:NSUTF8StringEncoding error:nil];
    WKContentRuleListStore *store = [WKContentRuleListStore storeWithURL:path.URLByDeletingLastPathComponent];
    __block WKContentRuleList *list;
    [store compileContentRuleListForIdentifier:@"probe" encodedContentRuleList:json completionHandler:^(WKContentRuleList *item, NSError *err) {
        require(item != nil, err.localizedDescription);
        list = item;
    }];
    until(^BOOL { return list != nil; });
    Counter *counter = [Counter new];
    WKWebViewConfiguration *config = [WKWebViewConfiguration new];
    config.websiteDataStore = WKWebsiteDataStore.nonPersistentDataStore;
    [config setURLSchemeHandler:counter forURLScheme:@"agcprobe"];
    WKWebView *view = [[WKWebView alloc] initWithFrame:CGRectMake(0,0,400,400) configuration:config];
    view.navigationDelegate = counter;
    NSArray *sites = @[@"doubleclick.net", @"a.b.google-analytics.com", @"notdoubleclick.net", @"doubleclick.net.example.org"];
    for (int i=0; i<3; i++) {
        counter.hosts = [NSMutableSet set];
        counter.finished = NO;
        if (i == 1) [config.userContentController addContentRuleList:list];
        if (i == 2) [config.userContentController removeContentRuleList:list];
        NSMutableString *html = [NSMutableString string];
        for (NSString *host in sites) [html appendFormat:@"<img src='agcprobe://%@/%d'>",host,i];
        [view loadHTMLString:html baseURL:nil];
        until(^BOOL { return counter.finished; });
        NSArray *expected = i == 1 ? [sites subarrayWithRange:NSMakeRange(2,2)] : sites;
        require([counter.hosts isEqual:[NSSet setWithArray:expected]], counter.hosts.description);
        NSLog(@"PASS: phase %d: %lu local requests",i,(unsigned long)counter.hosts.count);
    }
}}