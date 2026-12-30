// Simulator control only. No browser source, PHP, FFI or Metal renderer is linked.
#import <UIKit/UIKit.h>
#import <WebKit/WebKit.h>
#if !TARGET_OS_SIMULATOR
#error This control must never be packaged for devices
#endif

int myphp_ext_soak_memory(uint64_t values[6]);
int myphp_ext_soak_trips(void);
void myphp_ext_soak_keyboard(uint32_t values[3]);

static void later(double seconds, dispatch_block_t work) {
    dispatch_after(dispatch_time(DISPATCH_TIME_NOW, (int64_t)(seconds * NSEC_PER_SEC)), dispatch_get_main_queue(), work);
}

@interface ControlApp : UIResponder <UIApplicationDelegate>
@end
@implementation ControlApp
@end

// Match the staged scene manifest without including the framework launcher.
@interface MyphpSceneDelegate : UIResponder <UIWindowSceneDelegate, WKNavigationDelegate>
@property(nonatomic, strong) UIWindow *window;
@end
@implementation MyphpSceneDelegate {
    NSMutableArray<WKWebView *> *_tabs;
    NSHashTable<WKWebView *> *_live;
    UITextField *_field;
    WKWebsiteDataStore *_store;
    NSString *_directory, *_mode, *_url;
    NSInteger _round, _rounds, _step;
    NSUInteger _edits, _focusSessions, _inputReloads;
    uint32_t _previousKeyboardShows;
    BOOL _failed, _draft, _held, _reload;
}

- (void)log:(NSDictionary *)data {
    NSMutableDictionary *row = data.mutableCopy;
    row[@"pid"] = @(getpid());
    NSData *json = [NSJSONSerialization dataWithJSONObject:row options:0 error:nil];
    FILE *file = fopen([_directory stringByAppendingPathComponent:@"events.jsonl"].fileSystemRepresentation, "a");
    if (!file || !json) abort();
    fwrite(json.bytes, 1, json.length, file);
    fputc('\n', file);
    fclose(file);
}

- (void)fail:(NSString *)message {
    if (!_failed) [self log:@{@"error": message}];
    _failed = YES;
}

- (void)scene:(UIScene *)scene willConnectToSession:(UISceneSession *)session options:(UISceneConnectionOptions *)options {
    NSDictionary *env = NSProcessInfo.processInfo.environment;
    _directory = [NSTemporaryDirectory() stringByAppendingPathComponent:env[@"AGC_SOAK_ID"]];
    _mode = env[@"AGC_SOAK_MODE"];
    _held = [_mode isEqual:@"held"];
    _reload = [_mode isEqual:@"reload"];
    _draft = _held || _reload || [_mode isEqual:@"draft"];
    _rounds = [env[@"AGC_SOAK_ROUNDS"] integerValue];
    _tabs = [NSMutableArray array];
    _live = NSHashTable.weakObjectsHashTable;
    _store = WKWebsiteDataStore.nonPersistentDataStore;
    self.window = [[UIWindow alloc] initWithWindowScene:(UIWindowScene *)scene];
    self.window.rootViewController = [UIViewController new];
    UIView *root = self.window.rootViewController.view;
    root.backgroundColor = UIColor.systemBackgroundColor;
    _field = [[UITextField alloc] initWithFrame:CGRectMake(20, 70, root.bounds.size.width - 40, 48)];
    _field.borderStyle = UITextBorderStyleRoundedRect;
    _field.keyboardType = UIKeyboardTypeWebSearch;
    _field.returnKeyType = UIReturnKeyGo;
    _field.autocapitalizationType = UITextAutocapitalizationTypeNone;
    _field.autocorrectionType = UITextAutocorrectionTypeNo;
    _field.spellCheckingType = UITextSpellCheckingTypeNo;
    [root addSubview:_field];
    [self.window makeKeyAndVisible];
    later(1, ^{
        if (myphp_ext_soak_trips() != 0) return [self fail:@"Expected one active scene"];
        [self open:@"https://example.com/"];
    });
}

- (void)open:(NSString *)url {
    _url = url;
    WKWebViewConfiguration *config = [WKWebViewConfiguration new];
    config.websiteDataStore = _store;
    UIView *root = self.window.rootViewController.view;
    CGRect frame = CGRectMake(0, 134, root.bounds.size.width, root.bounds.size.height - 134);
    WKWebView *web = [[WKWebView alloc] initWithFrame:frame configuration:config];
    web.navigationDelegate = self;
    _tabs.lastObject.hidden = YES;
    [_tabs addObject:web];
    [_live addObject:web];
    [root addSubview:web];
    [web loadRequest:[NSURLRequest requestWithURL:[NSURL URLWithString:url]]];
}

- (void)webView:(WKWebView *)web didFinishNavigation:(WKNavigation *)nav {
    if (web != _tabs.lastObject || ![web.URL.absoluteString isEqual:_url] || ![web.title isEqual:@"Example Domain"]) {
        return [self fail:@"Unexpected document"];
    }
    later(0.1, ^{ [self next]; });
}

- (void)webView:(WKWebView *)web didFailProvisionalNavigation:(WKNavigation *)nav withError:(NSError *)error {
    [self fail:@"Failed provisional navigation"];
}
- (void)webView:(WKWebView *)web didFailNavigation:(WKNavigation *)nav withError:(NSError *)error {
    [self fail:@"Failed navigation"];
}

- (void)next {
    if (_failed) return;
    if (++_step > 11) {
        [self report:YES];
        return [self closeLast];
    }
    NSString *url = [NSString stringWithFormat:@"https://example.%@/#%ld", _step % 2 ? @"org" : @"com", (long)_step];
    if ([_mode isEqual:@"direct"]) return [self open:url];
    _field.text = @"";
    if (_held && _step > 1) {
        if (!_field.isFirstResponder) return [self fail:@"Lost continuous focus"];
    } else {
        if (_field.isFirstResponder || ![_field becomeFirstResponder]) {
            return [self fail:@"Cannot start a new field session"];
        }
        _focusSessions++;
    }
    later(0.4, ^{
        [self->_field setMarkedText:@"exa" selectedRange:NSMakeRange(3, 0)];
        if (!self->_field.markedTextRange) return [self fail:@"Missing marked text"];
        later(0.1, ^{
            [self->_field insertText:url];
            if (self->_field.markedTextRange || ![self->_field.text isEqual:url]) return [self fail:@"Incorrect input"];
            self->_edits++;
            later(0.1, ^{
                if (!self->_field.isFirstResponder) return [self fail:@"Unexpected dismissal"];
                if (self->_reload) {
                    [self->_field reloadInputViews];
                    self->_inputReloads++;
                }
                if ((!self->_held || self->_step == 11) && ![self->_field resignFirstResponder]) {
                    return [self fail:@"Cannot dismiss field"];
                }
                if (self->_draft) later(0.4, ^{ [self next]; });
                else [self open:url];
            });
        });
    });
}

- (void)closeLast {
    if (_failed) return;
    if (_tabs.count == 1) {
        later(0.8, ^{
            [self report:NO];
            [self awaitHost:300];
        });
        return;
    }
    WKWebView *web = _tabs.lastObject;
    web.navigationDelegate = nil;
    [web removeFromSuperview];
    [_tabs removeLastObject];
    _tabs.lastObject.hidden = NO;
    later(0.1, ^{ [self closeLast]; });
}

- (void)report:(BOOL)full {
    NSUInteger count = full && !_draft ? 12 : 1;
    uint64_t v[6];
    uint32_t keyboard[3];
    myphp_ext_soak_keyboard(keyboard);
    BOOL direct = [_mode isEqual:@"direct"];
    NSUInteger rounds = (NSUInteger)_round + 1;
    NSUInteger edits = direct ? 0 : rounds * 11;
    if (_edits != edits || _focusSessions != (_held ? rounds : edits) || _inputReloads != (_reload ? edits : 0)
        || (direct && keyboard[0] != 0) || (full && !direct && keyboard[0] <= _previousKeyboardShows)) {
        return [self fail:@"Invalid input workload or missing software keyboard"];
    }
    if (full) _previousKeyboardShows = keyboard[0];
    if (_tabs.count != count || _live.allObjects.count != count || _field.isFirstResponder
        || ![_tabs.firstObject.URL.absoluteString isEqual:@"https://example.com/"] || !myphp_ext_soak_memory(v)) {
        return [self fail:@"Invalid native checkpoint"];
    }
    [self log:@{@"phase":full ? @"full" : @"return", @"round":@(_round), @"trips":@(myphp_ext_soak_trips()),
                @"edits":@(_edits), @"focusSessions":@(_focusSessions), @"inputReloads":@(_inputReloads),
                @"keyboardShows":@(keyboard[0]), @"minHeight":@(keyboard[1]), @"maxHeight":@(keyboard[2]),
                @"mounted":@(count), @"time":@(NSDate.date.timeIntervalSince1970), @"physical":@(v[0]),
                @"mallocUsed":@(v[1]), @"mallocCapacity":@(v[2]), @"mallocBlocks":@(v[3]),
                @"defaultUsed":@(v[4]), @"defaultBlocks":@(v[5])}];
}

- (void)awaitHost:(int)remaining {
    if (_failed) return;
    NSString *file = [_directory stringByAppendingPathComponent:[NSString stringWithFormat:@"%ld-return", (long)_round]];
    if (!remaining) return [self fail:@"Host did not acknowledge"];
    if (![NSFileManager.defaultManager fileExistsAtPath:file]) {
        later(0.05, ^{ [self awaitHost:remaining - 1]; });
    } else if (_round == _rounds) {
        [self log:@{@"done":@(_rounds)}];
    } else {
        _step = 0;
        _round++;
        [self next];
    }
}
@end

int main(int argc, char **argv) {
    @autoreleasepool { return UIApplicationMain(argc, argv, nil, NSStringFromClass(ControlApp.class)); }
}
