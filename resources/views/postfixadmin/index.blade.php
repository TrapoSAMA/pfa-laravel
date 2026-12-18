{{-- Derived from Postfix Admin public/index.php, GPL-2.0-or-later. --}}
<!doctype html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Welcome to Postfix Admin</title>
    </head>
    <body>
      <main>
        <img id="login_header_logo" src="{{ asset('images/pfa-laravel.png') }}" width="210" alt="PFA Laravel" />
        <h1>Welcome to Postfix Admin</h1>
        <h2>What is it?</h2>
        <p>Postfix Admin is a web based interface to configure and manage a Postfix based email server for many users.</p>
        <p>Postfix Admin can also be used to </p>
        <ul>
            <li>Forward email to other addresses</li>
            <li>Configure vacation/out-of-office auto responses</li>
            <li>Add/edit/remove mail accounts</li>
            <li>Add/edit/remove domains</li>
            <li>Broadcast emails to all users of the system</li>
            <li>Set quota on mailboxes</li>
            <li>And more...</li>
        </ul>

        <h2>Licensing</h2>
        <p>Postfix admin is released under the following license :</p>

        <code>
        This program is free software; you can redistribute it and/or modify
        it under the terms of the GNU General Public License 2 as published by
        the Free Software Foundation.
        </code>

        <p>See the following <a href="http://www.fsf.org/licenses/gpl-2.0.txt">FSF GPL2 page</a> for further information on the license.</p>

        <h2>What now?</h2>

        <ol>
            <li>Read the <a href='https://raw.githubusercontent.com/postfixadmin/postfixadmin/master/INSTALL.md'>INSTALL.md</a> file</li>
            <li>Under section 4 of the INSTALL.md file it shows how to create a config.local.php file (in: <code>pfa-config/config.local.php</code>). </li>
            <li>Then visit <a href="{{ route('postfixadmin.setup') }}">setup.php</a> to check all requirements are met, and to create a superadmin account.</li>
        </ol>

        <p><b>Once you have configured Postfixadmin, this page will be replaced with a login page.</b></p>

        <p> If you still encounter any problems, please check the documentation and website for more information.</p>

        <h2>Postfix Admin Web sites</h2>

        <p>For further help, or documentation please check the github issue tracker -</p>
        <ul>
            <li><a href="https://github.com/postfixadmin/postfixadmin">GitHub - Postfix Admin</a> web site</li>
        </ul>

      </main>
    </body>
</html>
