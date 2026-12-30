#import <TargetConditionals.h>
#if !TARGET_OS_SIMULATOR && !defined(AGC_INPUT_MEMORY_FIXTURE)
#error Only build the scene probe in an isolated fixture
#endif

#import <UIKit/UIKit.h>

// Input commits can succeed with the software keyboard minimized. Keep the
// actual reported frame heights separate from the number of commits.
static unsigned shows, minHeight = UINT_MAX, maxHeight;
void myphp_ext_soak_keyboard(uint32_t values[3]) {
    values[0] = shows;
    values[1] = shows ? minHeight : 0;
    values[2] = maxHeight;
}

// Main-thread only. Count a trip only after this scene has left AND reactivated.
int myphp_ext_soak_trips(void) {
    static __weak UIScene *observed;
    static BOOL away;
    static int trips;
    static id background, active, keyboard;
    if (!NSThread.isMainThread) return -1;
    NSSet<UIScene *> *scenes = UIApplication.sharedApplication.connectedScenes;
    if (scenes.count != 1) return -1;
    if (!background) {
        observed = scenes.anyObject;
        NSNotificationCenter *center = NSNotificationCenter.defaultCenter;
        keyboard = [center addObserverForName:UIKeyboardDidShowNotification object:nil queue:nil
                                   usingBlock:^(NSNotification *note) {
            NSValue *frame = note.userInfo[UIKeyboardFrameEndUserInfoKey];
            if (!frame || !NSThread.isMainThread) return;
            unsigned height = (unsigned)CGRectGetHeight(frame.CGRectValue);
            ++shows;
            minHeight = MIN(minHeight, height);
            maxHeight = MAX(maxHeight, height);
        }];
        background = [center addObserverForName:UISceneDidEnterBackgroundNotification object:observed
                                          queue:nil usingBlock:^(NSNotification *note) {
            away = YES;
        }];
        active = [center addObserverForName:UISceneDidActivateNotification object:observed
                                      queue:nil usingBlock:^(NSNotification *note) {
            if (away) ++trips;
            away = NO;
        }];
    }
    return scenes.anyObject == observed && observed.activationState == UISceneActivationStateForegroundActive
        ? trips : -1;
}
