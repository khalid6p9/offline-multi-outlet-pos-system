# MatrixPOS — Offline Multi-Outlet Point of Sale System

A PHP and MySQL-based point-of-sale application designed to help businesses manage sales, inventory, customers, suppliers, purchases, expenses, outlets, terminals, and staff from a locally hosted installation.

> **Project status:** Community project / active development. This repository is provided as a starting point for testing, learning, and collaboration. Review and test it thoroughly before using it for real business operations.

## Overview

MatrixPOS is built with plain PHP and MySQL. It does not require Laravel, Composer, or a separate Node.js backend. You can run it on a local server such as XAMPP, or deploy it to a PHP/MySQL hosting environment.

The application includes multi-company and multi-outlet management features, role-based user access, sales and purchase workflows, inventory tracking, and administrative subscription/package controls.

## Features

### Point of Sale & Sales
- POS sales interface with a cart.
- Product lookup and barcode/QR input support.
- Customer selection and due-sale workflow.
- Sales history and printable invoices/receipts.
- Sales reports and printable reports.
- Stock availability checks during checkout.

### Inventory & Purchasing
- Product and category management.
- SKU and barcode fields.
- Stock quantity and low-stock alerts.
- Purchase entry and purchase history.
- Supplier management.
- Low-stock listing.

### Customers & Finance
- Customer records and customer details.
- Customer due tracking and due-payment records.
- Customer points / membership system.
- Expense management.
- Currency and receipt settings.

### Multi-Outlet & Staff Management
- Company/client records.
- Multiple outlets/branches.
- POS terminals.
- User roles including Super Admin, Owner, Manager, Outlet Manager, and Cashier.
- User and activity-log management.

### Administration
- Package/plan management and client-specific pricing/limits.
- Subscription and renewal request workflows.
- Client notifications and logs.
- Database backup utilities.
- Login OTP and password-reset OTP workflows (email delivery configuration may be required depending on the deployment).

### Interface
- Responsive web interface.
- Language support files are included.
- Web app manifest and service-worker files are included.

> Feature availability and behavior may depend on the installed database schema and application configuration. Please report reproducible issues through GitHub Issues.

## Technology Stack

- **Backend:** PHP (plain PHP; no framework)
- **Database:** MySQL / MariaDB
- **Frontend:** HTML, CSS, JavaScript
- **UI libraries:** Bootstrap 5.3.3 and Bootstrap Icons (loaded from public CDNs in the current source)
- **Local development:** XAMPP or another PHP + MySQL environment

## Requirements

- PHP with PDO MySQL support.
- MySQL or MariaDB.
- Apache or another web server configured for PHP.
- A modern browser.

The exact minimum PHP/MySQL versions have not yet been formally documented. Use a currently supported PHP release and a compatible MySQL/MariaDB version, then test the installation in your environment.

## Installation (Local XAMPP)

1. Install and open [XAMPP](https://www.apachefriends.org/).
2. Start **Apache** and **MySQL**.
3. Copy the project folder into XAMPP's `htdocs` directory. For example:

   ```text
   C:\xampp\htdocs\matrixpos
   ```

4. Open phpMyAdmin:

   ```text
   http://localhost/phpmyadmin
   ```

5. Create a database, for example `matrixpos`.
6. Open the installer in your browser:

   ```text
   http://localhost/matrixpos/install.php
   ```

7. Enter the database details:
   - Database host: `localhost`
   - Database name: `matrixpos` (or the name you created)
   - Database username: commonly `root` for a default local XAMPP setup
   - Database password: use the password configured for your MySQL account
8. Enter the Super Admin name, email, and a strong password, then run the installer.
9. After installation, sign in using the Super Admin credentials you created.

**Important:** The installer creates the database tables and writes a local `config.php` file containing database credentials. Keep that file private and never commit it to Git.

## Internet / Offline Notes

The PHP application and database can run on a computer or local network without a remote application server. However, the current source references Bootstrap, Bootstrap Icons, and QR-code JavaScript libraries from public CDNs. Therefore, the interface may need an internet connection to load those assets unless you download and serve the libraries locally.

The included `service-worker.js` currently does not implement offline asset caching. For a fully internet-independent installation, the external frontend libraries must be bundled locally and offline caching must be implemented and tested. Do not assume that every feature works offline until this has been verified.

## Configuration & Security

- The installer creates `config.php` locally.
- `config.example.php` is a template; replace its placeholder values only in your local deployment.
- Never publish real database passwords, API keys, SMTP credentials, private customer data, backups, or production configuration files.
- Use strong passwords and HTTPS when accessed over a network.
- Restrict access to installer and maintenance scripts after setup, and review server permissions.
- Keep regular, tested database backups.
- Do not expose a production database directly to the public internet.

Before accepting real customer or business data, conduct a security review and test authorization boundaries, backups/restores, sales calculations, stock updates, and multi-outlet data separation.

## Updating an Existing Installation

1. Back up the project files and database first.
2. Review the changes before replacing existing files.
3. Preserve your existing `config.php`.
4. If the release includes database changes, follow the migration/update instructions supplied with that release.
5. Test login, POS checkout, inventory, reports, and outlet permissions after updating.

Do not run database update scripts on a production database without a verified backup.

## Contributing

Contributions are welcome!

1. Fork this repository.
2. Create a feature branch:

   ```bash
   git checkout -b feature/your-feature-name
   ```

3. Make your changes and test them locally.
4. Commit your work:

   ```bash
   git add .
   git commit -m "Add: describe your change"
   ```

5. Push your branch and open a Pull Request.

### Before opening a Pull Request

- Explain the problem and the proposed solution.
- Include clear steps to reproduce bug fixes.
- Add screenshots for user-interface changes when useful.
- Test the affected workflows.
- Do not include credentials, database dumps, customer information, or generated backups.
- Keep changes focused and avoid unrelated formatting changes.

For bugs and feature requests, open a GitHub Issue and include your environment details (PHP version, MySQL/MariaDB version, browser, and steps to reproduce). Remove all passwords and personal data from logs and screenshots.

## Roadmap

Potential areas for community contributions:

- Bundle frontend dependencies locally for reliable offline operation.
- Implement and test service-worker caching for offline-ready screens.
- Add automated tests for sales, stock, permissions, and multi-outlet isolation.
- Improve installation and database migration tooling.
- Expand documentation and screenshots.
- Review security, backup, and restore workflows.

## License

No open-source license has been specified in this repository yet. Until a license is added, the project should not be assumed to grant permission to copy, modify, redistribute, or use the code commercially.

If you intend this to be a true open-source project, choose and add an appropriate license file (for example, MIT or Apache-2.0) after deciding the permissions you want to grant.

---

**Maintainer:** [@khalid6p9](https://github.com/khalid6p9)  
**Repository:** https://github.com/khalid6p9/offline-multi-outlet-pos-system
