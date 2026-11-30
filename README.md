# EZ WhatsApp

EZ WhatsApp adds WhatsApp session and messaging management to Arrocy EZ Dashboard, with session controls, message sending, and API documentation.

## Requirement

Install and configure [Arrocy EZ Dashboard](https://github.com/arrocy/ez-dashboard) first. This plugin is an extension of the dashboard and cannot be installed by itself.

## Installation

No need to clone this repository. Install the plugin with Composer.

Run these commands from the EZ Dashboard project root. Add the GitHub repository before requiring the package:

```sh
composer config repositories.ez-whatsapp vcs https://github.com/arrocy/ez-whatsapp
composer require arrocy/ez-whatsapp:dev-main
```

Run the plugin's database migrations:

```sh
php artisan migrate
```

After installation, use the **WhatsApp** menu in the dashboard workspace to manage sessions, send messages, and open the API documentation.
