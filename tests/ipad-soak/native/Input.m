#import <TargetConditionals.h>
#if !TARGET_OS_SIMULATOR && !defined(AGC_INPUT_MEMORY_FIXTURE)
#error Only build the input probe in an isolated fixture
#endif

#import <UIKit/UIKit.h>
#import <MetalKit/MetalKit.h>

// Only drive the workspace renderer, never a web page or a system field.
static UIView<UITextInput> *focused(UIView *view) {
    if (view.isFirstResponder && [view isKindOfClass:MTKView.class]
        && [view conformsToProtocol:@protocol(UITextInput)]) {
        return (UIView<UITextInput> *)view;
    }
    for (UIView *child in view.subviews) {
        UIView<UITextInput> *found = focused(child);
        if (found) return found;
    }
    return nil;
}

static UIView<UITextInput> *editor(void) {
    for (UIScene *scene in UIApplication.sharedApplication.connectedScenes) {
        if (scene.activationState != UISceneActivationStateForegroundActive
            || ![scene isKindOfClass:UIWindowScene.class]) continue;
        return focused(((UIWindowScene *)scene).keyWindow);
    }
    return nil;
}

static __weak UIView<UITextInput> *previous;

// Begin, commit and check dismissal on separate UI turns. Do not hold the editor alive.
int myphp_ext_soak_input(int step, const char *url) {
    if (!NSThread.isMainThread) return 0;
    UIView<UITextInput> *field = editor();
    if (step == 0) return !field && !previous.markedTextRange;
    if (!field) return 0;
#if defined(AGC_INPUT_MEMORY_FIXTURE)
    if (step == 3) {
        if (field != previous || field.markedTextRange) return 0;
        for (int i = 0; i < 3; i++) [field deleteBackward];
        return 1;
    }
#endif
    if (step == 1) {
        if (field.markedTextRange) return 0;
        previous = field;
        [field setMarkedText:@"exa" selectedRange:NSMakeRange(3, 0)];
        return field.markedTextRange != nil;
    }
    if (step != 2 || field != previous || !field.markedTextRange || !url) return 0;
    [field insertText:[NSString stringWithUTF8String:url]];
    return !field.markedTextRange;
}
