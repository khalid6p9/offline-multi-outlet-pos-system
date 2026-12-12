# Contributing to MatrixPOS

Thank you for your interest in contributing to MatrixPOS! Contributions that improve reliability, usability, documentation, accessibility, and security are welcome.

## Before you start

- Read the project README and the setup instructions in `README_BANGLA.txt`.
- Check existing [issues](../../issues) and [pull requests](../../pulls) before starting work.
- For a significant change, open an issue first to discuss the approach.
- Do not submit real customer data, database dumps, passwords, API keys, private configuration files, or other secrets.

## Development setup

1. Install a local PHP and MySQL/MariaDB environment, such as XAMPP.
2. Clone your fork:

   ```bash
   git clone https://github.com/YOUR-USERNAME/offline-multi-outlet-pos-system.git
   cd offline-multi-outlet-pos-system
   ```

3. Create a local database and follow the installation instructions in the project README.
4. Keep your local configuration and credentials out of Git. Use `config.example.php` as a reference and never commit your real `config.php`.
5. Test your changes locally before opening a pull request.

> The exact setup may vary by operating system and PHP/MySQL version. If the documented setup does not work, please open an issue with your environment details and the error message, after removing secrets and personal data.

## Making a change

1. Fork the repository.
2. Create a focused branch:

   ```bash
   git checkout -b fix/short-description
   ```

3. Make the smallest coherent change that addresses the issue.
4. Follow the existing PHP, SQL, HTML, CSS, and JavaScript conventions in the files you edit.
5. Avoid unrelated formatting changes and unnecessary dependencies.
6. Update documentation when behavior, setup, or configuration changes.
7. Test the affected workflows, including relevant roles and outlet/terminal scenarios where applicable.
8. Commit with a clear message:

   ```bash
   git add .
   git commit -m "Fix: describe the change"
   ```

9. Push your branch and open a pull request against the repository's `main` branch.

## Pull request checklist

- [ ] The change has a clear purpose and relates to an issue or explains why it is needed.
- [ ] I tested the affected functionality locally.
- [ ] I updated documentation where necessary.
- [ ] I did not include credentials, private configuration, customer data, database backups, or generated files.
- [ ] I considered existing data and backward compatibility, especially for database changes.
- [ ] I described any database migration or manual update steps.
- [ ] I included screenshots for relevant user-interface changes, with private information hidden.

## Database and security-sensitive changes

- Never make destructive schema or data changes without explaining the impact and migration path.
- Preserve existing business records and transaction history unless the issue explicitly requires otherwise.
- Validate and authorize sensitive actions on the server; hiding a button in the interface is not authorization.
- Escape output and validate input. Use safe database access patterns and avoid exposing detailed errors or secrets to users.
- Do not add telemetry, external services, or network dependencies without discussing them in an issue first.

## Reporting bugs

Use the Bug Report issue template. Include reproducible steps, expected and actual behavior, and your environment (OS, PHP version, database version, and browser where relevant). Remove passwords, customer details, and other sensitive information from logs and screenshots.

## Suggesting features

Use the Feature Request issue template. Explain the problem, who would benefit, and the proposed workflow. Please discuss large changes before implementing them.

## Review process

Project maintainers may ask questions, request changes, or close contributions that are out of scope, unsafe, incomplete, or inconsistent with the project's direction. A pull request is not merged until it has been reviewed and approved by a maintainer.

Thank you for helping improve MatrixPOS!
