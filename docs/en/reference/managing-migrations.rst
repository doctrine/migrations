Managing Migrations
===================

Managing migrations with Doctrine is easy. You can execute migrations from the console and easily revert them. You also
have the option to write the SQL for a migration to a file instead of executing it from PHP.

Status
------

Now that we have a new migration created, run the ``status`` command to see
that the new migration is registered and ready to be executed:

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations status

    +----------------------------------------------------------------------------------------------------------------------+
    | Configuration                                                                                                        |
    +----------------------+----------------------+------------------------------------------------------------------------+
    | Storage              | Type                 | Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration |
    |                      | Table Name           | doctrine_migration_versions                                            |
    |                      | Column Name          | version                                                                |
    |----------------------------------------------------------------------------------------------------------------------|
    | Database             | Driver               | Doctrine\DBAL\Driver\PDO\MySQL\Driver                                  |
    |                      | Name                 | migrations_docs_example                                                |
    |----------------------------------------------------------------------------------------------------------------------|
    | Versions             | Previous             | Already at first version                                               |
    |                      | Current              | 0                                                                      |
    |                      | Next                 | MyProject\Migrations\Version20180601193057                             |
    |                      | Latest               | MyProject\Migrations\Version20180601193057                             |
    |----------------------------------------------------------------------------------------------------------------------|
    | Migrations           | Executed             | 0                                                                      |
    |                      | Executed Unavailable | 0                                                                      |
    |                      | Available            | 1                                                                      |
    |                      | New                  | 1                                                                      |
    |----------------------------------------------------------------------------------------------------------------------|
    | Migration Namespaces | MyProject\Migrations | /data/doctrine/migrations-docs-example/lib/MyProject/Migrations        |
    +----------------------+----------------------+------------------------------------------------------------------------+

.. note::

    To display a list of all available migration versions along with their status and description, run the
    ``migrations:list`` (or ``list-migrations``) command.

As you can see we have a new migration version available and it is ready to be executed. The problem
is, it does not have anything in it so nothing would be executed! Let's add some code to it and add a new table:

.. code-block:: php

    <?php

    declare(strict_types=1);

    namespace MyProject\Migrations;

    use Doctrine\DBAL\Schema\Schema;
    use Doctrine\Migrations\AbstractMigration;

    /**
     * Auto-generated Migration: Please modify to your needs!
     */
    final class Version20180601193057 extends AbstractMigration
    {
        public function getDescription(): string
        {
            return 'This is my example migration.';
        }

        public function up(Schema $schema): void
        {
            $this->addSql('CREATE TABLE example_table (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(255) DEFAULT NULL, PRIMARY KEY(id))');
        }

        public function down(Schema $schema): void
        {
            $this->addSql('DROP TABLE example_table');
        }
    }

Dry Run
-------

Now we are ready to give it a test! First lets just do a dry-run to make sure it produces the SQL we expect:

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations migrate --dry-run

                        My Project Migrations


    Executing dry run of migration up to MyProject\Migrations\Version20180601193057 from 0

      ++ migrating MyProject\Migrations\Version20180601193057

         -> CREATE TABLE example_table (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(255) DEFAULT NULL, PRIMARY KEY(id))

      ++ migrated (took 60.9ms, used 8M memory)

      ------------------------

      ++ finished in 69.4ms
      ++ used 8M memory
      ++ 1 migrations executed
      ++ 1 sql queries

Executing Multiple Migrations
-----------------------------

Everything looks good so we can remove the ``--dry-run`` option and actually execute the migration.

.. note::

    The ``migrate`` command will execute multiple migrations if there are multiple new unexecuted migration versions
    available. It will attempt to go from the current version to the latest version available.

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations migrate

                        My Project Migrations


    WARNING! You are about to execute a database migration that could result in schema changes and data loss. Are you sure you wish to continue? (y/n)y
    Migrating up to MyProject\Migrations\Version20180601193057 from 0

      ++ migrating MyProject\Migrations\Version20180601193057

         -> CREATE TABLE example_table (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(255) DEFAULT NULL, PRIMARY KEY(id))

      ++ migrated (took 47.7ms, used 8M memory)

      ------------------------

      ++ finished in 49.1ms
      ++ used 8M memory
      ++ 1 migrations executed
      ++ 1 sql queries

Executing Single Migrations
---------------------------

You may want to just execute a single migration up or down. You can do this with the ``execute`` command:

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations execute MyProject\Migrations\Version20180601193057 --down
    WARNING! You are about to execute a database migration that could result in schema changes and data lost. Are you sure you wish to continue? (y/n)y

      ++ migrating MyProject\Migrations\Version20180601193057

         -> DROP TABLE example_table

      ++ migrated (took 42.6ms, used 8M memory)

No Interaction
--------------

Alternately, if you wish to run the migrations in an unattended mode, we can add the ``--no-interaction`` option and then
execute the migrations without any extra prompting from Doctrine.

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations migrate --no-interaction

                        My Project Migrations


    Migrating up to MyProject\Migrations\Version20180601193057 from 0

      ++ migrating MyProject\Migrations\Version20180601193057

         -> CREATE TABLE example_table (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(255) DEFAULT NULL, PRIMARY KEY(id))

      ++ migrated (took 46.5ms, used 8M memory)

      ------------------------

      ++ finished in 47.3ms
      ++ used 8M memory
      ++ 1 migrations executed
      ++ 1 sql queries

By checking the status again after using either method you will see everything is updated:

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations status

    +----------------------------------------------------------------------------------------------------------------------+
    | Configuration                                                                                                        |
    +----------------------+----------------------+------------------------------------------------------------------------+
    | Storage              | Type                 | Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration |
    |                      | Table Name           | doctrine_migration_versions                                            |
    |                      | Column Name          | version                                                                |
    |----------------------------------------------------------------------------------------------------------------------|
    | Database             | Driver               | Doctrine\DBAL\Driver\PDO\MySQL\Driver                                  |
    |                      | Name                 | migrations_docs_example                                                |
    |----------------------------------------------------------------------------------------------------------------------|
    | Versions             | Previous             | 0                                                                      |
    |                      | Current              | MyProject\Migrations\Version20180601193057                             |
    |                      | Next                 | Already at latest version                                              |
    |                      | Latest               | MyProject\Migrations\Version20180601193057                             |
    |----------------------------------------------------------------------------------------------------------------------|
    | Migrations           | Executed             | 1                                                                      |
    |                      | Executed Unavailable | 0                                                                      |
    |                      | Available            | 1                                                                      |
    |                      | New                  | 0                                                                      |
    |----------------------------------------------------------------------------------------------------------------------|
    | Migration Namespaces | MyProject\Migrations | /data/doctrine/migrations-docs-example/lib/MyProject/Migrations        |
    +----------------------+----------------------+------------------------------------------------------------------------+

Reverting Migrations
--------------------

The ``migrate`` command optionally accepts a version or version alias to migrate to. By default it will try to migrate up
from the current version to the latest version. If you pass a version that is older than the current version,
it will migrate down. To rollback to the the first version you can use the ``first`` version alias:

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations migrate first

                        My Project Migrations


    WARNING! You are about to execute a database migration that could result in schema changes and data loss. Are you sure you wish to continue? (y/n)y
    Migrating down to 0 from MyProject\Migrations\Version20180601193057

      -- reverting MyProject\Migrations\Version20180601193057

         -> DROP TABLE example_table

      -- reverted (took 38.4ms, used 8M memory)

      ------------------------

      ++ finished in 39.5ms
      ++ used 8M memory
      ++ 1 migrations executed
      ++ 1 sql queries

Now if you run the ``status`` command again, you will see that the database is back to the way it was before:

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations status

    +----------------------------------------------------------------------------------------------------------------------+
    | Configuration                                                                                                        |
    +----------------------+----------------------+------------------------------------------------------------------------+
    | Storage              | Type                 | Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration |
    |                      | Table Name           | doctrine_migration_versions                                            |
    |                      | Column Name          | version                                                                |
    |----------------------------------------------------------------------------------------------------------------------|
    | Database             | Driver               | Doctrine\DBAL\Driver\PDO\MySQL\Driver                                  |
    |                      | Name                 | migrations_docs_example                                                |
    |----------------------------------------------------------------------------------------------------------------------|
    | Versions             | Previous             | Already at first version                                               |
    |                      | Current              | 0                                                                      |
    |                      | Next                 | MyProject\Migrations\Version20180601193057                             |
    |                      | Latest               | MyProject\Migrations\Version20180601193057                             |
    |----------------------------------------------------------------------------------------------------------------------|
    | Migrations           | Executed             | 0                                                                      |
    |                      | Executed Unavailable | 0                                                                      |
    |                      | Available            | 1                                                                      |
    |                      | New                  | 1                                                                      |
    |----------------------------------------------------------------------------------------------------------------------|
    | Migration Namespaces | MyProject\Migrations | /data/doctrine/migrations-docs-example/lib/MyProject/Migrations        |
    +----------------------+----------------------+------------------------------------------------------------------------+

Version Aliases
---------------

You can use version aliases when executing migrations. This is for your convenience so you don't have to always know
the version number. The following aliases are available:

- ``first`` - Migrate down to before the first version.
- ``prev`` - Migrate down to before the previous version.
- ``next`` - Migrate up to the next version.
- ``latest`` - Migrate up to the latest version.

Here is an example where we migrate to the latest version and then revert back to the first:

.. code-block:: bash

    $ ./vendor/bin/doctrine-migrations migrate latest
    $ ./vendor/bin/doctrine-migrations migrate first

Writing Migration SQL Files
---------------------------

You can optionally choose to not execute a migration directly on a database from PHP and instead output all the SQL
statement to a file. This is possible by using the ``--write-sql`` option:

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations migrate --write-sql

                        My Project Migrations


    Executing dry run of migration up to MyProject\Migrations\Version20180601193057 from 0

      ++ migrating MyProject\Migrations\Version20180601193057

         -> CREATE TABLE example_table (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(255) DEFAULT NULL, PRIMARY KEY(id))

      ++ migrated (took 55ms, used 8M memory)

      ------------------------

      ++ finished in 60.7ms
      ++ used 8M memory
      ++ 1 migrations executed
      ++ 1 sql queries
    -- Migrating from 0 to MyProject\Migrations\Version20180601193057


    Writing migration file to "/data/doctrine/migrations-docs-example/doctrine_migration_20180601172528.sql"

Now if you have a look at the ``doctrine_migration_20180601172528.sql`` file you will see the would be
executed SQL outputted in a nice format:

.. code-block:: sh

    $ cat doctrine_migration_20180601172528.sql
    -- Doctrine Migration File Generated on 2018-06-01 17:25:28

    -- Version MyProject\Migrations\Version20180601193057
    CREATE TABLE example_table (id INT AUTO_INCREMENT NOT NULL, title VARCHAR(255) DEFAULT NULL, PRIMARY KEY(id));
    INSERT INTO doctrine_migration_versions (version, executed_at) VALUES ('MyProject\Migrations\Version20180601193057', CURRENT_TIMESTAMP);

The ``--write-sql`` option also accepts an optional value for where to write the sql file. It can be a relative path
to a file that will write to the current working directory:

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations migrate --write-sql=migration.sql

Or it can be an absolute path to the file:

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations migrate --write-sql=/path/to/migration.sql

Or it can be a directory and it will write the default filename to it:

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations migrate --write-sql=/path/to/directory

Managing the Version Table
--------------------------

Sometimes you may need to manually mark a migration as migrated or not. You can use the ``version`` command for this.

.. caution::

    Use caution when using the ``version`` command. If you delete a version from the table and then run the ``migrate``
    command, that migration version will be executed again.

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations version 'MyProject\Migrations\Version20180601193057' --add

Or you can delete that version:

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations version 'MyProject\Migrations\Version20180601193057' --delete

This command does not actually execute any migrations, it just adds or deletes the version from the version table where
we track whether or not a migration version has been executed or not.

Renaming the Namespace of Executed Migrations
---------------------------------------------

The version table records each executed migration by its fully qualified class name. When you move your migrations to
another namespace, the ``status`` command lists the executed migrations as unavailable, and the ``migrate`` command
treats the moved migrations as new and executes them again. Before you migrate, use the ``rename-namespace`` command to
rename the namespace of the executed migrations in the version table:

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations rename-namespace 'MyProject\Migrations' 'MyProject\Database\Migrations'

The command renames every executed migration whose class name starts with the old namespace, including migrations in
nested namespaces, and keeps the time each migration was executed at and how long it took to execute. It renames
nothing when the new name of a migration is already in the version table or is longer than the version column allows,
and nothing when no executed migration is in the old namespace.

.. caution::

    The command removes each old version and adds the new one in two separate steps, without a transaction. Do not run
    it while migrations are executed, and back up the version table before you run it.

This command does not actually execute any migrations, it just renames the versions in the version table.

:ref:`Next Chapter: Generating Migrations <generating-migrations>`
