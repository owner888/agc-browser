#if !defined(AGC_INPUT_MEMORY_FIXTURE)
#error Only build the keyboard observer in the isolated input memory fixture
#endif
#import <UIKit/UIKit.h>
#include <stdlib.h>

static uint32_t shown, hidden, notifications, height;
static BOOL visible;

void myphp_ext_soak_keep_awake(void) {
    UIApplication.sharedApplication.idleTimerDisabled = YES;
}

// Called on the main thread in the fixture process, never in the product build.
void myphp_ext_input_memory_watch(void) {
    static id showObserver, hideObserver;
    if (showObserver) return;
    myphp_ext_soak_keep_awake();
    NSNotificationCenter *center = NSNotificationCenter.defaultCenter;
    showObserver = [center addObserverForName:UIKeyboardDidShowNotification object:nil queue:NSOperationQueue.mainQueue
                                   usingBlock:^(NSNotification *note) {
        ++notifications;
        NSValue *end = note.userInfo[UIKeyboardFrameEndUserInfoKey];
        UIWindow *window = nil;
        for (UIScene *scene in UIApplication.sharedApplication.connectedScenes) {
            if (scene.activationState == UISceneActivationStateForegroundActive && [scene isKindOfClass:UIWindowScene.class]) {
                window = ((UIWindowScene *)scene).keyWindow;
                break;
            }
        }
        if (!window || !end) return;
        CGRect frame = [window convertRect:end.CGRectValue fromCoordinateSpace:window.windowScene.screen.coordinateSpace];
        CGRect overlap = CGRectIntersection(frame, window.bounds);
        // Reject floating keyboards and accessory-only bars. Count only a new docked presentation.
        BOOL docked = CGRectGetWidth(overlap) >= CGRectGetWidth(window.bounds) * 0.75 && CGRectGetHeight(overlap) >= 100
            && CGRectGetMaxY(overlap) >= CGRectGetMaxY(window.bounds) - 1;
        if (docked && !visible) ++shown;
        visible = docked;
        height = visible ? (uint32_t)CGRectGetHeight(overlap) : 0;
    }];
    hideObserver = [center addObserverForName:UIKeyboardDidHideNotification object:nil queue:NSOperationQueue.mainQueue
                                   usingBlock:^(__unused NSNotification *note) {
        if (visible) ++hidden;
        visible = NO;
        height = 0;
    }];
}

// PHP is embedded in UIKit callbacks; do not unwind the callback with PHP exit.
void myphp_ext_input_memory_finish(int status) {
    UIApplication.sharedApplication.idleTimerDisabled = NO;
    dispatch_async(dispatch_get_main_queue(), ^{ exit(status); });
}

void myphp_ext_input_memory_keyboard(uint32_t values[5]) {
    values[0] = visible;
    values[1] = shown;
    values[2] = hidden;
    values[3] = notifications;
    values[4] = height;
}
