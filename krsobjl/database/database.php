<?php
require_once 'utility_db.php';
require_once 'DatabaseBackup.php';

/*
 * KPDO LIBRARY
 */
require_once 'kpdo/iDriverDB.php';
require_once 'kpdo/iStatement.php';
require_once 'kpdo/iKPDO.php';
require_once 'kpdo/KPDO.php';
require_once 'kpdo/KPODException.php';
require_once 'kpdo/SqlGuard.php';
require_once 'kpdo/imp/MysqlDriver.php';
require_once 'kpdo/imp/MysqlStatement.php';
require_once 'kpdo/imp/ODBCDriver.php';
require_once 'kpdo/imp/ODBCStatement.php';

/*
 * SCHEMA (tables and columns known to the framework)
 */
require_once 'schema/FieldSchema.php';
require_once 'schema/TableSchema.php';
require_once 'schema/SchemaRepository.php';

/*
 * ORM (rows of the registered tables, on top of the schema)
 */
require_once 'orm/OrmException.php';
require_once 'orm/OrmDialect.php';
require_once 'orm/OrmExpr.php';
require_once 'orm/OrmParser.php';
require_once 'orm/OrmCompiler.php';
require_once 'orm/OrmConditions.php';
require_once 'orm/OrmQuery.php';
require_once 'orm/OrmTable.php';
require_once 'orm/OrmNamedQuery.php';
require_once 'orm/Orm.php';
?>