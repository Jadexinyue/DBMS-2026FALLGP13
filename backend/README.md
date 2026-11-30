# SmartDine local restaurant service

Apache serves all 14 English pages using the same HTML, styles and image assets as the GitHub Pages preview. Each Apache page loads its own database-backed controller. The application transaction records live in MariaDB. GitHub Pages serves `docs/` directly.

## Local setup

The project handoff includes the launcher, browser tests and database scripts. For a standard Windows XAMPP installation, set the PowerShell environment variable `$env:SMARTDINE_XAMPP` to the installation directory. For portable XAMPP, extract the `apache`, `php` and `mysql` directories under `.local-smartdine/xampp/`. From the handoff's `Project` directory, the following commands initialize the database from the four numbered 27 November scripts, start the service and test reservations.

```powershell
python tools/local_reservations.py init
python tools/local_reservations.py start
python tests/live_reservations.py
```

With the verified single-file handoff, a fresh workspace can run `python tools/local_reservations.py init-handoff` and then `python tools/local_reservations.py start`. The initializer provisions the eight service accounts and creates private demonstration logins for the host, server, kitchen, cashier and manager under `.local-smartdine/demo-*.json`. Guests can register, book and read their receipts; seated guests can enter their table number or scan its existing QR link. Run `python tools/local_reservations.py stop` to stop this instance. [Restaurant home](http://127.0.0.1:8766/) · [Reservations](http://127.0.0.1:8766/reservations.html) · [Tableside menu](http://127.0.0.1:8766/qr-order.html)

## Connecting another Apache installation

For a standard local XAMPP Apache at `http://localhost/Group13/`, initialize the handoff from the project workspace, add the single `Include` line printed by the launcher to Apache's `httpd.conf` and restart that Apache. The generated fragment maps the public directory and shared assets, routes page requests to PHP and locates the private credentials. The project database must be running. The following settings also support a manually configured virtual host.

1. On an empty MariaDB 10.4+ instance, import the verified `SmartDine_完整后端.sql` from the project handoff folder. It creates both databases, loads the sample data and menu images, installs three routines and twenty triggers, and grants privileges to eight initially locked service accounts. Select a different local password for each role and unlock it with `ALTER USER 'sd_guest'@'localhost' IDENTIFIED BY '<new local password>' ACCOUNT UNLOCK`, substituting each account name. The original four-file 27 November release can also be used with the workspace initializer.
2. Enable PHP 8.1+ with `pdo_mysql` and `mbstring`. Give PHP a private, writable session directory. The restaurant uses `Asia/Singapore` time.
3. Bind the local Apache virtual host to loopback. Set its document root to `backend/public/` with `DirectoryIndex index.php` and `FallbackResource /index.php`. Map `/assets/` to `docs/assets/` and allow read access to both directories. Keep the sibling `docs/` directory available to the PHP renderer.
4. Set Apache's `SMARTDINE_CONFIG` environment variable to an absolute path to a private JSON file outside the repository and document root. Set `dsn` to a PDO MySQL DSN selecting `SmartDine` with `charset=utf8mb4`. Under `accounts`, supply the local passwords for `sd_auth`, `sd_guest`, `sd_host`, `sd_service`, `sd_kitchen`, `sd_checkout`, `sd_staff` and `sd_manager`.
5. Assign each kitchen employee to the stations they cover in **Operations**. The initializer assigns the demo cook and demo manager to the five stations used by the current menu. Other employees retain their individual assignments.

The ER model describes the 24 core `SmartDine` tables. The 10 `SmartDineWeb` tables support booking capacity and contact details, repeat-safe orders and seating, kitchen assignments, staff requests, review replies, expenses and tip calculation records. PHP uses eight service accounts with table and column grants by business module. Receipt reads for the host and bill access for a signed-in or table-bound guest use `sd_checkout`. PHP checks the workspace or visit ownership, the payment mode and the right to view a member's points.

## Reservation workflow

- Sign-in verifies the bcrypt hash in `USER_ACCOUNT`. The PHP session identifies the customer or employee. Host access uses the employee's active account and their host, supervisor or general manager assignment.
- A guest can create, list and cancel their own reservations. The server derives `customer_id` from the session and serializes the capacity check for the chosen service time. Managers can change the configured slots and capacities. Booking and contact information are committed together.
- The host queue lists confirmed bookings from today onward. A lookup by reservation number also retrieves earlier or completed bookings. Seating locks the table and reservation, checks capacity, maintenance and active occupancy, then inserts `DINING_SESSION` and updates the reservation and table in one transaction.
- A repeat of the same booking submission returns the original reservation number. A repeat of the same seating returns the existing session. Historical reservations imported from the unified bundle can be used without an entry in the companion table.

## Tableside ordering and kitchen workflow

- A short table number, full table code or `qr-order.html?table=<table_id>&session=<session_id>` binds a browser to the active visit. A persistent table-only link resolves the current visit on entry. The full link pins the expected visit. Each subsequent read or submission verifies that the bound visit is still active at that table.
- A seated walk-in can submit anonymously. The local QR trigger validates an active linked account when the dining visit has a customer. A browser binds the table and visit together, and the order references that visit. An old QR link cannot place an order on a later visit.
- The first round creates the table's order. Each submission snapshots the current menu price per portion, saves the guest's instructions, recalculates the order's 8% tax using decimal arithmetic and commits the quantities and retry key together. A later round uses the same order.
- The kitchen reads and updates tickets at the signed-in employee's assigned stations. Each portion moves from `QUEUED` to `PREPARING` to `READY`. The sub-order's aggregate state changes in the same transaction. Open tableside pages and the kitchen board refresh automatically.
- On a new active visit with an empty order history, `python tests/live_tableside.py --visit <id> --place` submits one portion and advances it to ready. The retained T07 visit #76639 has departed. Its original order #79639 and receipt #84451 remain available through the customer's dining history or a staff receipt lookup.

## Settlement, employees and management

- Servers add POS rounds and mark individual ready portions as served. Cashiers and bound guests settle the entire bill. A transaction locks the order, verifies the quoted amount, records one successful payment, posts optional rewards and credits the service-period tip pool. Returning the existing receipt makes repeated payment confirmations safe.
- A host confirms departure and releases the dirty table after cleaning. The cleaning request names the departed visit, so a delayed confirmation cannot release the table from a subsequent visit.
- My dining uses account ownership and browser-bound visit credentials. Eligible guests can read receipts and post one review after departure. Only the rewards owner and authorized staff see personal points. Employees can open their own shifts, clock in with or without a scheduled shift, and submit requests.
- Managers can review requests, schedule qualified employees, configure the menu and BLOB images, maintain tables and service times, audit membership and attendance, review income and expenses, and reply to reviews. The default report covers 30 calendar days through the latest recorded activity. Explicit ranges are honored, including empty periods. Sales include tax and report tips separately.
- Eligible scheduled Server and Bartender work earns tips in proportion to completed time after breaks, prorated across pool boundaries. Allocation locks the pool, rounds to cents by largest remainder with employee ID as tie-breaker, and saves the posting basis. The local eligibility trigger uses the one-second precision of the attendance data.
- The API returns measured database time in the `Server-Timing` header. The last completed database request is visible in the page footer. The private runtime configuration and application credentials belong outside the repository.
