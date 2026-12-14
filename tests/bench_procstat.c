// One line per process for tests/bench_compare.php: pid, parent, responsible pid, memory and CPU time, executable path.
// The responsible pid is the app macOS accounts a process to, as Activity Monitor groups them: a WebKit browser's web
// content processes are launched by the system, not by the browser, and are its children in no process tree. Memory is
// the physical footprint, Activity Monitor's Memory column, not the RSS, which counts shared pages in every process.
// CPU time is the user and system time used so far, in nanoseconds (rusage counts mach time units on Apple silicon).
// Built and run by bench_compare.php with xcrun clang; macOS only.
#include <libproc.h>
#include <mach/mach_time.h>
#include <stdio.h>
#include <stdlib.h>
#include <sys/resource.h>

extern pid_t responsibility_get_pid_responsible_for_pid(pid_t pid); // libsystem, undeclared in the SDK

int main(void)
{
    mach_timebase_info_data_t tb;
    mach_timebase_info(&tb);
    int count = proc_listallpids(NULL, 0);
    if (count <= 0) { perror("proc_listallpids"); return 1; }
    pid_t* pids = calloc((size_t)count + 64, sizeof(pid_t));
    count = proc_listallpids(pids, (int)(((size_t)count + 64) * sizeof(pid_t)));
    for (int i = 0; i < count; i++) {
        const pid_t pid = pids[i];
        if (pid <= 0) continue;
        struct proc_bsdinfo info;
        if (proc_pidinfo(pid, PROC_PIDTBSDINFO, 0, &info, sizeof info) != sizeof info) continue;
        struct rusage_info_v4 usage;
        if (proc_pid_rusage(pid, RUSAGE_INFO_V4, (rusage_info_t*)&usage) != 0) continue; // another user's
        char path[PROC_PIDPATHINFO_MAXSIZE];
        if (proc_pidpath(pid, path, sizeof path) <= 0) path[0] = '\0';
        const unsigned long long cpu = (usage.ri_user_time + usage.ri_system_time) * tb.numer / tb.denom;
        printf("%d\t%d\t%d\t%llu\t%llu\t%s\n", pid, info.pbi_ppid, responsibility_get_pid_responsible_for_pid(pid),
            (unsigned long long)usage.ri_phys_footprint, cpu, path);
    }
    free(pids);
    return 0;
}
