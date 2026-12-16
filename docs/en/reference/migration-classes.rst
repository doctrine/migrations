Migration Classes
=================

Migration classes must extend ``Doctrine\Migrations\AbstractMigration`` and at a minimum they must implement the ``up``
and ``down`` methods. You can easily generate a blank migration to modify with the following command:

.. code-block:: sh

    $ ./vendor/bin/doctrine-migrations generate
    Generated new migration class to "/data/doctrine/migrations-docs-example/lib/MyProject/Migrations/Version20180601193057.php"

    To run just this migration for testing purposes, you can use migrations:execute --up 'MyProject\Migrations\Version20180601193057'

    To revert the migration you can use migrations:execute --down 'MyProject\Migrations\Version20180601193057'

The above command will generate a PHP class with the path to it visible like above. Here is what the blank
migration looks like:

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
            return '';
        }

        public function up(Schema $schema): void
        {
            // this up() migration is auto-generated, please modify it to your needs

        }

        public function down(Schema $schema): void
        {
            // this down() migration is auto-generated, please modify it to your needs

        }
    }

Methods to Implement
--------------------

The ``AbstractMigration`` class provides a few methods you can override to define additional behavior for the migration.

isTransactional
~~~~~~~~~~~~~~~

Override this method if you want to disable transactions in a migration. It defaults to true.

.. code-block:: php

    public function isTransactional(): bool
    {
        return false;
    }

.. note::

    Some database platforms like MySQL or Oracle do not support DDL
    statements in transactions and may or may not implicitly commit the
    transaction opened by this library as soon as they encounter such a
    statement, and before running it. Make sure to read the manual of
    your database platform to know what is actually happening.
    ``isTransactional()`` does not guarantee that statements are wrapped
    in a single transaction. To learn more about this, read the
    :doc:`dedicated explanation <../explanation/implicit-commits>`.

getDescription
~~~~~~~~~~~~~~

Override this method if you want to provide a description for your migration. The value returned here
will get outputted when you run the ``./vendor/bin/doctrine-migrations migrations:list`` command.

.. code-block:: php

    public function getDescription(): string
    {
        return 'The description of my awesome migration!';
    }

preUp
~~~~~

This method gets called before the ``up()`` is called.

.. code-block:: php

    public function preUp(Schema $schema): void
    {
    }

postUp
~~~~~

This method gets called after the ``up()`` is called.

.. code-block:: php

    public function postUp(Schema $schema): void
    {
    }

preDown
~~~~~~~

This method gets called before the ``down()`` is called.

.. code-block:: php

    public function preDown(Schema $schema): void
    {
    }

postDown
~~~~~~~~

This method gets called after the ``down()`` is called.

.. code-block:: php

    public function postDown(Schema $schema): void
    {
    }

Methods to Call
---------------

The ``AbstractMigration`` class provides a few methods you can call in your migrations to perform various functions.

warnIf
~~~~~~

Warn with a message if some condition is met.

.. code-block:: php

    public function up(Schema $schema): void
    {
        $this->warnIf(true, 'Something might be going wrong');

        // ...
    }

abortIf
~~~~~~~

Abort the migration if some condition is met:

.. code-block:: php

    public function up(Schema $schema): void
    {
        $this->abortIf(true, 'Something went wrong. Aborting.');

        // ...
    }

skipIf
~~~~~~

Skip the migration if some condition is met.

.. code-block:: php

    public function up(Schema $schema): void
    {
        $this->skipIf(true, 'Skipping this migration.');

        // ...
    }

addSql
~~~~~~

You can use the ``addSql`` method within the ``up`` and ``down`` methods. Internally the ``addSql`` calls are passed
to the executeQuery method in the DBAL. This means that you can use the power of prepared statements easily and that
you don't need to copy paste the same query with different parameters. You can just pass those different parameters
to the addSql method as parameters.

.. code-block:: php

    public function up(Schema $schema): void
    {
        $users = [
            ['name' => 'mike', 'id' => 1],
            ['name' => 'jwage', 'id' => 2],
            ['name' => 'ocramius', 'id' => 3],
        ];

        foreach ($users as $user) {
            $this->addSql('UPDATE user SET happy = true WHERE name = :name AND id = :id', $user);
        }
    }

write
~~~~~

Write some debug information to the console.

.. code-block:: php

    public function up(Schema $schema): void
    {
        $this->write('Doing some cool migration!');

        // ...
    }

throwIrreversibleMigrationException
~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~~

If a migration cannot be reversed, you can use this exception in the ``down`` method to indicate such.
The ``throwIrreversibleMigrationException`` method accepts an optional message to output.

.. code-block:: php

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();

        // ...
    }

The Schema argument
-------------------

With the default schema diff provider, the ``$schema`` passed to
``up()`` and ``down()`` represents a copy of the starting schema. Changes to
that copy do not run SQL immediately. After the method returns, the
executor compares the starting schema with the modified copy and queues
the SQL needed to apply the differences for the current database platform.

.. note::

    The default provider loads the database schema lazily. Accessing
    ``$schema`` can trigger database introspection, which adds overhead
    when replaying many migrations. A migration that only queues explicit
    SQL with ``addSql()`` and leaves the schema unused, including in its
    lifecycle hooks, avoids that introspection.

Use ``addSql()`` to queue explicit SQL, for example to update data.
Use either a schema change or explicit SQL for a particular DDL operation,
not both. Explicit SQL is queued before the SQL generated from the schema
diff. If a data update depends on a column created by the same migration,
queue both statements via ``addSql()`` in the required order or split them
into separate migrations.

:ref:`Next Chapter: Managing Migrations <managing-migrations>`
