PHP_ARG_ENABLE([zendtop],
  [whether to enable zendtop profiler support],
  [AS_HELP_STRING([--enable-zendtop], [Enable zendtop profiler extension])],
  [no])

if test "$PHP_ZENDTOP" != "no"; then
  PHP_CHECK_LIBRARY(pthread, pthread_create, [
    PHP_ADD_LIBRARY(pthread, 1, ZENDTOP_SHARED_LIBADD)
  ])
  PHP_SUBST(ZENDTOP_SHARED_LIBADD)
  PHP_NEW_EXTENSION(zendtop, zendtop.c, $ext_shared)
fi
