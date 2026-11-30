<?php

namespace App\Support\Pfa;

// Derived from Postfix Admin model/CliDelete.php. See licenses/postfixadmin.

# $Id$
/**
 * class to handle 'delete' in Cli
 */

class CliDelete extends Shell
{
    /**
     * Execution method always used for tasks
     */
    public function execute()
    {
        if (empty($this->args)) {
            return $this->__interactive();
        }

        if (!empty($this->args[0])) {
            return $this->__handle($this->args[0]);
        }
    }

    /**
     * Interactive mode
     */
    protected function __interactive()
    {
        $module = $this->cliHandlerModule();

        $question = "Which $module do you want to delete?";
        $address = $this->in($question);

        $question = "Do you really want to delete '$address'?";
        $create = $this->in($question, array('y','n'));

        if ($create == 'y') {
            return $this->__handle($address);
        }
    }

    /**
    * actually delete something
    *
    * @param string address to delete
    */
    protected function __handle($address)
    {
        $handler =  new $this->handler_to_use($this->new);

        if ($handler instanceof AccountWrite) {
            $result = $handler->remove($address);
            if ($result['errors'] !== []) {
                $this->err($result['errors']);
            }
            if (!$result['saved']) {
                return 1;
            }
            $this->out($result['messages']);
            return 0;
        }

        if (!$handler->init($address)) {
            $this->err($handler->errormsg);
            return 1;
        }

        if (!$handler->delete()) {
            $this->err($handler->errormsg);
            return 1;
        }
        $this->out($handler->infomsg);
        return 0;
    }

    /**
    * Display help contents
    *
    * @access public
    */
    public function help()
    {
        $module = $this->cliHandlerModule();

        $this->out(
            "Usage:

    postfixadmin-cli $module delete

        Deletes $module in interactive mode.

- or -

    postfixadmin-cli $module delete <address>

        Deletes $module <address> in non-interactive mode.
"
        );
        $this->_stop(1);
    }
}

/* vim: set expandtab softtabstop=4 tabstop=4 shiftwidth=4: */
