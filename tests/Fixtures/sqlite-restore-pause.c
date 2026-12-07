/* Linux CI fixture only. Pause an actual SQLite restore after a successful
 * write to the target database, not after a journal write or before copying.
 * No compiled artifact or dependency is shipped to applications. */
#define _GNU_SOURCE
#include <dlfcn.h>
#include <errno.h>
#include <fcntl.h>
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <sys/stat.h>
#include <unistd.h>

static void pause_after_write(int fd, ssize_t written)
{
    int saved = errno;
    const char *target = getenv("SYMSVEL_SQLITE_FIXTURE_TARGET");
    const char *marker = getenv("SYMSVEL_SQLITE_FIXTURE_BARRIER");
    struct stat actual, expected;
    if (written > 0 && target && marker &&
        fstat(fd, &actual) == 0 && stat(target, &expected) == 0 &&
        actual.st_dev == expected.st_dev && actual.st_ino == expected.st_ino) {
        int out = open(marker, O_WRONLY | O_CREAT | O_EXCL | O_CLOEXEC, 0600);
        if (out >= 0) {
            char record[80];
            int length = snprintf(record, sizeof(record), "%ld %zd\n", (long)getpid(), written);
            if (length <= 0 || length >= (int)sizeof(record) ||
                write(out, record, (size_t)length) != length || close(out) != 0) {
                _exit(97);
            }
            raise(SIGSTOP);
        }
    }
    errno = saved;
}

ssize_t pwrite(int fd, const void *buf, size_t count, off_t offset)
{
    ssize_t (*real_write)(int, const void *, size_t, off_t) = dlsym(RTLD_NEXT, "pwrite");
    if (!real_write) _exit(98);
    ssize_t result = real_write(fd, buf, count, offset);
    pause_after_write(fd, result);
    return result;
}

ssize_t pwrite64(int fd, const void *buf, size_t count, off64_t offset)
{
    ssize_t (*real_write)(int, const void *, size_t, off64_t) = dlsym(RTLD_NEXT, "pwrite64");
    if (!real_write) _exit(98);
    ssize_t result = real_write(fd, buf, count, offset);
    pause_after_write(fd, result);
    return result;
}
