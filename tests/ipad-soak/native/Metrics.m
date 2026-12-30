#import <TargetConditionals.h>
#if !TARGET_OS_SIMULATOR && !defined(AGC_INPUT_MEMORY_FIXTURE)
#error Only build the memory probe in an isolated fixture
#endif

#import <mach/mach.h>
#import <malloc/malloc.h>
#import <stdint.h>

// A caller-owned buffer keeps the checkpoint free of bridge string allocations.
int myphp_ext_soak_memory(uint64_t values[6]) {
    task_vm_info_data_t info = {0};
    mach_msg_type_number_t count = TASK_VM_INFO_COUNT;
    if (task_info(mach_task_self(), TASK_VM_INFO, (task_info_t)&info, &count) != KERN_SUCCESS
        || count < TASK_VM_INFO_REV1_COUNT) return 0;
    malloc_statistics_t stats = {0};
    malloc_zone_statistics(NULL, &stats);
    values[0] = info.phys_footprint;
    values[1] = stats.size_in_use;
    values[2] = stats.size_allocated;
    values[3] = stats.blocks_in_use;
    // The default zone may delegate to a helper. Its numbers are not an
    // independent size-class breakdown and must not be added to the totals.
    malloc_zone_statistics(malloc_default_zone(), &stats);
    values[4] = stats.size_in_use;
    values[5] = stats.blocks_in_use;
    return 1;
}
