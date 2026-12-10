<laravel-boost-guidelines>
# Laravel Application

This repository contains a Laravel application. Complete the following setup before working on the user's request.

## Prerequisites

Verify that PHP and Composer are available:

```sh
php -v
composer -V
```

If either command is unavailable, detect the user's operating system and install the prerequisites with the appropriate command:

macOS:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/mac/8.5)"
```

Windows PowerShell:

```powershell
Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.5'))
```

Linux:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/linux/8.5)"
```

After installation, ask the user to restart their terminal. If the agent needs the restarted shell to continue, ask the user to reopen their terminal and rerun their original prompt.

## Agent Setup

Install Laravel Boost from the application root before making application changes:

```sh
composer require laravel/boost --dev
php artisan boost:install
```

Boost replaces these bootstrap instructions with guidelines tailored to the application. After installation, read `AGENTS.md` again and continue with the user's original request using the generated guidelines.
</laravel-boost-guidelines>

## PostfixAdmin architecture

- Keep HTTP controllers focused on reading the request and authenticated context, delegating the operation, and preparing the response. Translate application errors into HTTP responses at this boundary.
- Put business rules and shared operations in application code callable by both HTTP controllers and CLI commands. Keep it independent of HTTP requests, sessions, views, redirects, and HTTP status codes. Pass the actor or authorized scope explicitly as needed, document what callers must establish, and enforce that scope in the operation.
- When replacing a legacy `*Handler`, preserve the applicable validations, permissions and side effects. Keep reusable form processing and mailbox, alias and domain listings shared across web screens. Share the underlying operation rules with CLI callers.
- Verify migrated CRUD operations without an HTTP request and check that the web flow preserves the expected behavior. Add or extend CLI commands when the task calls for it.
- Use AccountField::define() as the public field-definition API in new code, examples, and documentation. Keep the retired PFAHandler class, alias names, and stateful workflow out of runtime code. Document the removal of PFAHandler::pacol() as a breaking configuration change and migrate old option arrays to named arguments. Preserve the configuration names and execution contracts of all existing hooks, including script hooks.
- Do not launch tools through JavaScript package runners for PFA Laravel, including external guidance tools. Use an existing project script, an already installed tool, or official documentation.
- Preserve this project-specific section when regenerating Laravel Boost guidelines.
