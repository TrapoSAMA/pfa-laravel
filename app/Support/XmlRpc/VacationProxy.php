<?php

declare(strict_types=1);

namespace App\Support\XmlRpc;

// Derived from Postfix Admin public/xmlrpc.php, GPL-2.0-or-later.

use App\Support\Pfa\VacationHandler;

final class VacationProxy
{
    public function __construct(private readonly string $username) {}

    /**
     * @return boolean true if the vacation is removed successfully. Else false.
     */
    public function remove()
    {
        $vh = new VacationHandler($this->username);
        return $vh->remove();
    }

    /**
     * @return boolean true if vacation stuff is enabled in this instance of postfixadmin
     * and the user has the ability to make changes to it.
     */
    public function isVacationSupported()
    {
        $vh = new VacationHandler($this->username);
        return $vh->vacation_supported();
    }

    /**
     * @return boolean true if the user has an active vacation record etc.
     */
    public function checkVacation()
    {
        $vh = new VacationHandler($this->username);
        return $vh->check_vacation();
    }

    /**
     * @return array|bool - either array of vacation details or boolean false if the user has none.
     */
    public function getDetails()
    {
        $vh = new VacationHandler($this->username);
        return $vh->get_details();
    }

    /**
     * @param string $subject
     * @param string $body
     * @param int $interval_time
     * @param string $activeFrom
     * @param string $activeUntil
     * @return boolean true on success.
     * Whatiis @replyType?? for
     */
    public function setAway($subject, $body, $interval_time = 0, $activeFrom = '2000-01-01', $activeUntil = '2099-12-31')
    {
        $vh = new VacationHandler($this->username);
        return $vh->set_away($subject, $body, $interval_time, new \DateTimeImmutable($activeFrom), new \DateTimeImmutable($activeUntil));
    }
}
