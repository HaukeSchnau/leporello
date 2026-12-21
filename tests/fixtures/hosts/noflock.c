/*
 * Preloaded into PHP-FPM, this makes every flock(2) succeed without locking anything, like a host
 * whose file system accepts flock but does not exclude across web nodes.
 */
int flock(int fd, int operation)
{
    (void) fd;
    (void) operation;
    return 0;
}
