<?php

declare(strict_types=1);

namespace App\Support\XmlRpc;

// Derived from Postfix Admin public/xmlrpc.php, GPL-2.0-or-later.

use App\Support\Pfa\Vacation;

final class VacationProxy
{
    public function __construct(private readonly string $username, private readonly Vacation $vacation) {}

    /**
     * @return boolean true if the vacation is removed successfully. Else false.
     */
    public function remove()
    {
        return $this->vacation->disable($this->username, $this->username);
    }

    /**
     * @return boolean true if vacation stuff is enabled in this instance of postfixadmin
     * and the user has the ability to make changes to it.
     */
    public function isVacationSupported()
    {
        return $this->vacation->supported();
    }

    /**
     * @return boolean true if the user has an active vacation record etc.
     */
    public function checkVacation()
    {
        return $this->vacation->isAway($this->username);
    }

    /**
     * @return array|bool - either array of vacation details or boolean false if the user has none.
     */
    public function getDetails()
    {
        return $this->vacation->details($this->username);
    }

    /**
     * @param string $subject
     * @param string $body
     * @param int $interval_time
     * @param string $activeFrom
     * @param string $activeUntil
     * @return boolean true on success.
     */
    public function setAway($subject, $body, $interval_time = 0, $activeFrom = '2000-01-01', $activeUntil = '2099-12-31')
    {
        $until = func_num_args() < 5 ? $this->vacation->defaultEnd() : new \DateTimeImmutable($activeUntil);

        return $this->vacation->enable($this->username, $this->username, false, $subject, $body, $interval_time, new \DateTimeImmutable($activeFrom), $until);
    }
}
