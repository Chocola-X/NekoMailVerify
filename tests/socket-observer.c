#define _GNU_SOURCE
#include <dlfcn.h>
#include <netdb.h>
#include <netinet/in.h>
#include <stdio.h>
#include <stdlib.h>
#include <sys/socket.h>

static void trace(const char *operation, int port)
{
    const char *path = getenv("NMV_FIXTURE_SOCKET_LOG");
    if (path == NULL) {
        return;
    }
    FILE *out = fopen(path, "a");
    if (out != NULL) {
        fprintf(out, "%s %d\n", operation, port);
        fclose(out);
    }
}

int connect(int fd, const struct sockaddr *address, socklen_t length)
{
    int (*actual)(int, const struct sockaddr *, socklen_t) = dlsym(RTLD_NEXT, "connect");
    if (address && address->sa_family == AF_INET && length >= sizeof(struct sockaddr_in)) {
        trace("connect", ntohs(((const struct sockaddr_in *)address)->sin_port));
    } else if (address && address->sa_family == AF_INET6 && length >= sizeof(struct sockaddr_in6)) {
        trace("connect", ntohs(((const struct sockaddr_in6 *)address)->sin6_port));
    }
    return actual(fd, address, length);
}

int getaddrinfo(const char *node, const char *service, const struct addrinfo *hints, struct addrinfo **result)
{
    int (*actual)(const char *, const char *, const struct addrinfo *, struct addrinfo **) = dlsym(RTLD_NEXT, "getaddrinfo");
    trace("resolve", 0);
    return actual(node, service, hints, result);
}
