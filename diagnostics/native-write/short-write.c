#define _GNU_SOURCE
#include <arpa/inet.h>
#include <dlfcn.h>
#include <errno.h>
#include <fcntl.h>
#include <netinet/in.h>
#include <stdbool.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/socket.h>
#include <unistd.h>

/* Test only: one PHP CLI process, one disposable IPv4 loopback endpoint. */
static ssize_t (*real_send)(int, const void *, size_t, int);
static int injected_fd = -1;

static void record(const char *event, size_t requested, ssize_t sent)
{
    const char *path = getenv("LOCK_SHORT_WRITE_LOG");
    if (path == NULL) return;
    int fd = open(path, O_WRONLY | O_APPEND | O_CLOEXEC | O_NOFOLLOW);
    if (fd < 0) return;
    dprintf(fd, "%s %zu %zd\n", event, requested, sent);
    close(fd);
}

static bool test_peer(int fd)
{
    const char *port = getenv("LOCK_REDIS_TEST_PORT");
    if (port == NULL) return false;
    char *end;
    long value = strtol(port, &end, 10);
    if (*end != '\0' || value < 1 || value > 65535) return false;
    struct sockaddr_in peer = {0};
    socklen_t size = sizeof(peer);
    return getpeername(fd, (struct sockaddr *)&peer, &size) == 0
        && size == sizeof(peer) && peer.sin_family == AF_INET
        && peer.sin_addr.s_addr == htonl(INADDR_LOOPBACK)
        && ntohs(peer.sin_port) == value;
}

ssize_t send(int fd, const void *buf, size_t len, int flags)
{
    if (real_send == NULL) real_send = dlsym(RTLD_NEXT, "send");
    if (real_send == NULL) { errno = ENOSYS; return -1; }
    const char *armed = getenv("LOCK_SHORT_WRITE_ARM");
    const char *marker = getenv("LOCK_SHORT_WRITE_MARKER");
    if (armed == NULL || strcmp(armed, "1") != 0 || marker == NULL || *marker == '\0' || !test_peer(fd)) {
        return real_send(fd, buf, len, flags);
    }
    static const char prefix[] = "*7\r\n$4\r\nEVAL\r\n";
    bool target = len > sizeof(prefix) + 3 && memcmp(buf, prefix, sizeof(prefix) - 1) == 0
        && memmem(buf, len, marker, strlen(marker)) != NULL;
    if (target) {
        if (injected_fd >= 0) {
            record("REPLAY", len, -1);
            errno = EPIPE;
            return -1;
        }
        const char *bytes = buf;
        if (memcmp(bytes + len - 2, "\r\n", 2) != 0) {
            record("FIXTURE_FAILURE", len, -1);
            errno = EPIPE;
            return -1;
        }
        /* Deliver a genuine prefix, withhold the last argument byte and CRLF. */
        ssize_t sent = real_send(fd, buf, len - 3, flags);
        int saved = errno;
        if (sent != (ssize_t)(len - 3)) {
            record("FIXTURE_FAILURE", len, sent);
        } else {
            injected_fd = fd;
            record("SHORT", len, sent);
        }
        errno = saved;
        return sent;
    }
    if (injected_fd == fd) {
        /* PHP's stream writer may attempt to send the remaining suffix. */
        record("EPIPE", len, -1);
        errno = EPIPE;
        return -1;
    }
    return real_send(fd, buf, len, flags);
}
