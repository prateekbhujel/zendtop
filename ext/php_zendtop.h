#ifndef PHP_ZENDTOP_H
#define PHP_ZENDTOP_H

extern zend_module_entry zendtop_module_entry;
#define phpext_zendtop_ptr &zendtop_module_entry

#define PHP_ZENDTOP_VERSION "0.1.0"

#ifdef ZTS
#include "TSRM.h"
#endif

#endif /* PHP_ZENDTOP_H */
