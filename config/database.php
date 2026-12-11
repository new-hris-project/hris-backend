<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    // DB_CONNECTION names a connection below; DB_HR_MASTER_DATABASE is a database name (it can differ, e.g. hr_master_2026_ai).
    'default' => env('DB_CONNECTION', env('DB_HR_MASTER_DATABASE', 'sqlite')),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        // HRIS: its own database. hris = the application (limited rights), hris_owner = only for hris:migrate
        'hris' => [
            'driver' => 'mariadb',
            'host' => env('HRIS_DB_HOST', '127.0.0.1'),
            'port' => env('HRIS_DB_PORT', '3306'),
            'database' => env('HRIS_DB_DATABASE', 'hris'),
            'username' => env('HRIS_DB_USERNAME', ''),
            'password' => env('HRIS_DB_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'timezone' => '+00:00',
            'engine' => 'InnoDB',
        ],

        'hris_owner' => [
            'driver' => 'mariadb',
            'host' => env('HRIS_DB_HOST', '127.0.0.1'),
            'port' => env('HRIS_DB_PORT', '3306'),
            'database' => env('HRIS_DB_DATABASE', 'hris'),
            'username' => env('HRIS_OWNER_USERNAME', ''),
            'password' => env('HRIS_OWNER_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'timezone' => '+00:00',
            'engine' => 'InnoDB',
        ],
        // the login database of api-users-new (hr_master_2026.personal_access_token), read only, for the bridge of ESS and the recruitment
        // portal (config/hris_bridge.php). Its own read-only user; never the HRIS database user.
        'hris_users' => [
            'driver' => 'mariadb',
            'host' => env('HRIS_USERS_DB_HOST', '127.0.0.1'),
            'port' => env('HRIS_USERS_DB_PORT', '3307'),
            'database' => env('HRIS_USERS_DB_DATABASE', 'hr_master_2026'),
            'username' => env('HRIS_USERS_DB_USERNAME', 'none'),
            'password' => env('HRIS_USERS_DB_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
        ],

        // full-api: the old databases (payroll_2026, hr_master_2026, hr_transaksi_2026), read only, for hris:legacy-archive.
        // Its own read-only account; the queries name the database of every table.
        'hris_archive_source' => [
            'driver' => 'mariadb',
            'host' => env('HRIS_ARCHIVE_DB_HOST', '127.0.0.1'),
            'port' => env('HRIS_ARCHIVE_DB_PORT', '3306'),
            'database' => env('HRIS_ARCHIVE_DB_DATABASE', 'payroll_2026'),
            'username' => env('HRIS_ARCHIVE_DB_USERNAME', 'none'),
            'password' => env('HRIS_ARCHIVE_DB_PASSWORD', ''),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'engine' => 'InnoDB',
        ],

        'corpu' => [
            'driver' => 'mariadb',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_PREFIX', '').env('DB_DATABASE', 'corpu'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8',
            'collation' => 'utf8_general_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => false,
            'engine' => 'InnoDB',
            'options' => extension_loaded('pdo_mysql')
                ? array_filter([
                    (PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
                    PDO::ATTR_PERSISTENT => true,
                ])
                : [],
        ],
        'hr_master_2026' => [
            'driver' => 'mariadb',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_PREFIX', '').env('DB_HR_MASTER_DATABASE', 'hr_master_2026'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8',
            'collation' => 'utf8_general_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => false,
            'engine' => 'InnoDB',
            'options' => extension_loaded('pdo_mysql')
                ? array_filter([
                    (PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
                    PDO::ATTR_PERSISTENT => true,
                ])
                : [],
        ],
        'hr_transaksi_2026' => [
            'driver' => 'mariadb',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_PREFIX', '').env('DB_HR_TRANSAKSI_DATABASE', 'hr_transaksi_2026'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8',
            'collation' => 'utf8_general_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => false,
            'engine' => 'InnoDB',
            'options' => extension_loaded('pdo_mysql')
                ? array_filter([
                    (PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
                    PDO::ATTR_PERSISTENT => true,
                ])
                : [],
        ],
        'payroll_2026' => [
            'driver' => 'mariadb',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_PREFIX', '').env('DB_PAYROLL_DATABASE', 'payroll_2026'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8',
            'collation' => 'utf8_general_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => false,
            'engine' => 'InnoDB',
            'options' => extension_loaded('pdo_mysql')
                ? array_filter([
                    (PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
                    PDO::ATTR_PERSISTENT => true,
                ])
                : [],
        ],
        'ess_master' => [
            'driver' => 'mariadb',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_PREFIX', '').env('DB_ESS_MASTER_DATABASE', 'ess_master'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8',
            'collation' => 'utf8_general_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => false,
            'engine' => 'InnoDB',
            'options' => extension_loaded('pdo_mysql')
                ? array_filter([
                    (PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
                    PDO::ATTR_PERSISTENT => true,
                ])
                : [],
        ],
        'ess_transaction' => [
            // Trip locks serialize mutations; relation reloads after a wait must see the committed winner.
            'isolation_level' => 'READ COMMITTED',
            'driver' => 'mariadb',
            'url' => env('DATABASE_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_PREFIX', '').env('DB_ESS_TRN_DATABASE', 'ess_transaction'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => 'utf8',
            'collation' => 'utf8_general_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => false,
            'engine' => 'InnoDB',
            'options' => extension_loaded('pdo_mysql')
                ? array_filter([
                    (PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA) => env('MYSQL_ATTR_SSL_CA'),
                    PDO::ATTR_PERSISTENT => true,
                ])
                : [],
        ],
    ],
    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug(env('APP_NAME', 'laravel'), '_').'_database_'),
        ],

        'default' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
        ],

    ],

];
