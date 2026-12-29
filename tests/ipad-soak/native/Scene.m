#import <TargetConditionals.h>
#if !TARGET_OS_SIMULATOR
#error Only build the scene probe in the simulator fixture
#endif

#import <UIKit/UIKit.h>

// Main-thread only. Count a trip only after this scene has left AND reactivated.
int myphp_ext_soak_trips(void) {
    static __weak UIScene *observed;
    static BOOL away;
    static int trips;
    static id background, active;
    if (!NSThread.isMainThread) return -1;
    NSSet<UIScene *> *scenes = UIApplication.sharedApplication.connectedScenes;
    if (scenes.count != 1) return -1;
    if (!background) {
        observed = scenes.anyObject;
        NSNotificationCenter *center = NSNotificationCenter.defaultCenter;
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
