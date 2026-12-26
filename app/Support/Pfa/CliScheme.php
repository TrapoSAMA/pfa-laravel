<?php

namespace App\Support\Pfa;

// Derived from Postfix Admin model/CliScheme.php. See licenses/postfixadmin.

final class CliScheme extends CliTask
{
    public function execute(): int
    {
        $module = $this->module;

        $handler = $this->handler;
        $struct = $handler->getStruct();

        foreach ($struct as $field => $_) {
            if ($field == 'created') {
                $struct[$field]['db_code'] = '{DATE}';
            } elseif ($field == 'modified') {
                $struct[$field]['db_code'] = '{DATECURRENT}';
            } else {
                switch ($struct[$field]['type']) {
                    case 'int':
                        $struct[$field]['db_code'] = '{BIGINT}';
                        break;
                    case 'bool':
                        $struct[$field]['db_code'] = '{BOOLEAN}';
                        break;
                    default:
                        $struct[$field]['db_code'] = 'VARCHAR(255) {LATIN1} NOT NULL';
                }
            }
        }

        $this->display('For creating a new table with upgrade.php:');
        $this->display('');

        $this->display('db_query_parsed("');
        $table = table_by_key($module);

        $this->display("    CREATE TABLE {IF_NOT_EXISTS} $table  (");
        // TODO: $module is not really correct - $handler->db_table would be

        foreach (array_keys($struct) as $field) {
            if ($struct[$field]['not_in_db'] == 0 && $struct[$field]['dont_write_to_db'] == 0) {
                $this->display("        $field ".$struct[$field]['db_code'].',');
            }
        }

        $this->display('        INDEX domain(domain,username), // <--- change as needed');
        $this->display('        PRIMARY KEY ('.$handler->getId_field().')');
        $this->display('    ) {MYISAM} ');
        $this->display('");');

        $this->display('');
        $this->display(str_repeat('-', 60));
        $this->display('For adding fields with upgrade.php:');
        $this->display('');

        $prev_field = '';
        foreach (array_keys($struct) as $field) {
            if ($struct[$field]['not_in_db'] == 0 && $struct[$field]['dont_write_to_db'] == 0) {
                $this->display("        _db_add_field('$module', '$field',\t'".$struct[$field]['db_code']."',\t'$prev_field');");
                $prev_field = $field;
            }
        }

        $this->display('');
        $this->display(str_repeat('-', 60));
        $this->display('Note that the above is only a template.');
        $this->display('You might need to adjust some parts.');

        return 0;
    }

    public function help(): void
    {
        $this->display("Usage: postfixadmin-cli {$this->module} scheme");
        $this->display("       php artisan pfa:manage {$this->module} scheme");
    }
}
