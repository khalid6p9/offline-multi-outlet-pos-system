MatrixPOS Professional Starter - Beginner Friendly POS SaaS
===========================================================

এই ZIP ফাইলটি আগের MatrixPOS Starter-এর upgraded/professional version.
এটা plain PHP + MySQL দিয়ে বানানো, তাই Laravel/Composer লাগবে না। XAMPP বা Hostinger/cPanel দুই জায়গাতেই চালানো যাবে।

নতুন যা যোগ হয়েছে:
1. POS Sell page-এ Customer Search
   - এখন customer dropdown scroll করতে হবে না।
   - phone/name লিখলেই customer search result আসবে।
   - Due sale করতে হলে customer select করা বাধ্যতামূলক।

2. Customer Edit/Delete
   - Customer ভুল হলে edit করা যাবে।
   - Customer delete করলে old invoice/history নষ্ট না করে active list থেকে hide হবে।

3. Customer Point / Membership System
   - POS sale করার সময় customer select থাকলে points add হবে।
   - Default rule: প্রতি ৳100 sale = 1 point.
   - Settings page থেকে amount per point change করা যাবে।
   - Default auto reset: 3 মাস পর।
   - Settings page থেকে reset time customize করা যাবে।
   - Manual reset button আছে।
   - Customer page থেকে point history দেখা যাবে।

4. Category Edit/Delete
   - Category name edit করা যাবে।
   - Category delete করা যাবে।
   - Category delete করলে products delete হবে না; শুধু category empty হবে।

5. Professional Settings Page
   - Shop name, phone, address
   - Currency symbol
   - Receipt width: 80mm / 58mm / A4
   - Invoice footer
   - Point system settings
   - Reset all points now

6. Professional UI polish
   - Better cards, table, POS cart, search dropdown
   - Cashier navigation simplified
   - Stock limit check in POS cart

Fresh Install:
1. XAMPP start করুন: Apache + MySQL.
2. Folder টি htdocs এর ভিতরে রাখুন।
3. phpMyAdmin থেকে database create করুন, যেমন matrixpos.
4. Browser: http://localhost/matrixpos-pro/install.php
5. DB Host: localhost
6. DB Name: matrixpos
7. DB User: root
8. DB Password: খালি রাখুন যদি XAMPP default হয়।
9. Super Admin email/password দিয়ে install করুন।

Old MatrixPOS Starter থেকে Upgrade:
1. আগে আপনার পুরোনো folder backup রাখুন।
2. পুরোনো folder-এর config.php delete করবেন না। কারণ এতে DB info থাকে।
3. নতুন ZIP-এর files পুরোনো matrixpos-starter folder-এর ভিতরে copy/replace করুন।
4. Browser এ login করুন।
5. এই link একবার open করুন:
   http://localhost/matrixpos-starter/update_database.php
6. তারপর POS, Customers, Categories, Settings check করুন।

Important:
- Production/real client দেওয়ার আগে ভালোভাবে test করবেন।
- Real business এ ব্যবহার করার আগে backup, VAT/Mushak, data security, return/refund, user activity log, automated cloud backup যোগ করা উচিত।
- এটা professional starter/MVP; enterprise final POS না।

Point System Example:
- Settings এ points_per_amount = 100 থাকলে:
  ৳500 sale করলে customer পাবে 5 points.
- Reset every = 3 থাকলে:
  3 মাস পর সব points automatically 0 হবে।
- চাইলে Settings থেকে reset every 1/3/6/12 month করতে পারবেন।

Common Problem:
1. Page not found: folder location check করুন।
2. DB error: config.php এবং database info check করুন।
3. New features missing column error: update_database.php run করুন।
4. Due sale save হচ্ছে না: আগে customer select করুন।

Support Note:
কোনো error screenshot দিলে কোন file/line ঠিক করতে হবে বলে দেওয়া যাবে।

==============================
NEW UPDATE: BARCODE/QR + PACKAGE LIMITS
==============================

1) Barcode/QR Scanner কীভাবে কাজ করবে
- Barcode scanner/QR scanner সাধারণত keyboard-এর মতো কাজ করে।
- POS Sell page এ Search Product / Scan Barcode/QR box এ cursor রাখুন।
- Product barcode/QR scan করলে product cart এ add হবে।
- Scanner না থাকলে barcode/QR code manually type করে Enter চাপলেও test করতে পারবেন।

2) Product Inventory তে Scan করে Add/Update
- Products page এ উপরে Barcode / QR Inventory Scan box আছে।
- barcode/QR scan করলে যদি product থাকে, edit page open হবে এবং Quick Add Stock box দিয়ে stock বাড়াতে পারবেন।
- যদি product না থাকে, barcode field pre-filled হবে; product name/price/stock দিয়ে new product save করবেন।

3) Package System
Default package:
- Basic: 1 terminal, 5,000 products
- Premium: 3 terminals, 50,000 products
- Professional: 5 terminals, 100,000 products

4) Admin Panel থেকে Package Edit
- Super Admin login করুন
- Plans page এ যান
- Basic/Premium/Professional plan edit করতে পারবেন
- price, product limit, terminal limit, branch limit, features change করতে পারবেন

5) Client কে Package Assign/Custom Limit
- Super Admin > Clients page এ যান
- client create করার সময় package select করুন
- existing client row থেকে package/status/expiry update করুন
- Product Limit Override / Terminal Limit Override দিলে package limit override হবে

6) Terminal Limit কীভাবে count হচ্ছে
- Owner account terminal count এর বাইরে।
- Manager/Cashier active account terminal হিসেবে count হবে।
- Terminal limit শেষ হলে Staff page থেকে নতুন cashier/manager add করা যাবে না।

7) Update করার নিয়ম
- পুরোনো file replace করার পর এই link একবার run করুন:
  http://localhost/matrixpos-starter/update_database.php


==============================
TERMINAL / FLOOR-WISE POS UPDATE
==============================
1. Super Admin package-এ terminal limit set করবে: Basic 1, Premium 3, Professional 5।
2. Shop Owner login করে Terminals page থেকে Ground Floor Grocery, 2nd Floor Garments, 3rd Floor Restaurant এর মতো terminal create করবে।
3. Staff page থেকে cashier/manager কে নির্দিষ্ট terminal assign করবে।
4. Cashier login করলে তার sale সেই assigned terminal-এ save হবে।
5. Owner dashboard আজকের সব terminal মিলিয়ে total দেখাবে, নিচে terminal-wise breakdown দেখাবে।
6. Dashboard-এর today sale প্রতিদিন নতুন করে আজকের হিসাব দেখায়; পুরোনো sale হারাবে না, Sales/Reports page-এ history থাকবে।
7. Owner/manager POS screen থেকে প্রয়োজন হলে কোন terminal থেকে sell হচ্ছে সেটা select করতে পারবে। Cashier-এর ক্ষেত্রে terminal fixed থাকবে।

==============================
FLOOR-WISE INVENTORY UPDATE
==============================
এই update-এ প্রতিটা Terminal/Floor-এর জন্য আলাদা inventory যুক্ত করা হয়েছে।

ব্যবহার করার নিয়ম:
1. Shop Owner login করুন।
2. Terminals page থেকে floor/counter তৈরি করুন, যেমন:
   - Ground Floor Grocery
   - 2nd Floor Garments
   - 3rd Floor Restaurant
3. Products page-এ product add করার সময় Floor/Terminal select করুন।
4. একই barcode আলাদা floor/terminal-এ আলাদা product/stock হিসেবে রাখা যাবে।
5. Cashier/Manager Staff page থেকে যেই terminal-এ assign থাকবে, তার POS page-এ শুধু ওই terminal/floor-এর product show হবে। অন্য floor-এর product search/scan করলে আসবে না।
6. Shop Owner Products page-এ সব floor-এর product আলাদা আলাদা box হিসেবে দেখতে পারবে। প্রতিটা box-এর ভিতরে আলাদা search আছে।
7. Sale করার সময় stock শুধু selected/assigned terminal inventory থেকে কমবে।
8. Dashboard daily sale view reset হবে, কিন্তু পুরোনো sales history Sales/Reports page-এ থাকবে।

Update করার পরে একবার অবশ্যই চালাবেন:
http://localhost/matrixpos-starter/update_database.php

--- Update: Empty Fields + Change Back ---
- Product add form-এর purchase price, sale price, stock, low stock alert এখন শুরুতে empty থাকবে; 0 auto দেখাবে না।
- POS Sell page-এর Discount এবং Paid field শুরুতে empty থাকবে।
- Customer বেশি টাকা দিলে POS-এ Change / Back amount দেখাবে। Example: total 100, paid 200 হলে back 100 দেখাবে।
- Invoice print-এ Change / Back amount show হবে।
- Add Product form-এর Barcode / QR Code box এখন নিচে দেওয়া হয়েছে, যাতে সব information দেওয়ার পর scanner দিয়ে barcode scan করলে Enter সহ product save হয়।


CUSTOMER LIFETIME PURCHASE UPDATE
--------------------------------
- Customer list now shows Lifetime Purchase amount.
- Every sale with selected customer adds to that customer lifetime purchase total.
- Lifetime purchase does not auto reset. Only shop owner can reset it from Customer Details page.
- Customer Details page shows full shopping/invoice history, points history, due, sale count and lifetime total.
- Cashier/manager can view details, but only shop owner can reset/delete customer linked data.
- Owner-only Clear Customer Data detaches old invoices from that customer and resets due/points/lifetime total; invoices remain in Sales report so business accounting/history is not damaged.

LATEST UPDATE - FLOOR WISE CATEGORY
----------------------------------
1) Customer Details page থেকে Reset Lifetime Purchase button remove করা হয়েছে। Owner-only Clear Customer Data থাকবে।
2) Categories page-এ category add/edit করার সময় Floor/Terminal select করতে হবে।
3) Products page-এ product add করার সময় Floor/Terminal select করলে Category dropdown শুধু ওই floor-এর category দেখাবে।
4) Existing old categories update_database.php run করলে default/related terminal অনুযায়ী migrate হবে।

Update করার পর অবশ্যই এই URL একবার run করুন:
http://localhost/matrixpos-starter/update_database.php


==============================
DASHBOARD SALES RESET SYSTEM
==============================
Super Admin > Clients page থেকে প্রতি client-এর জন্য "Reset ON" চালু/বন্ধ করা যাবে।
Reset ON থাকলে শুধু Shop Owner dashboard-এ "Reset Today Dashboard Sales" button দেখাবে।
Owner button চাপলে আজকের dashboard/terminal breakdown 0 থেকে নতুন করে sale count করবে।
কোনো invoice/report delete হবে না। আগের sale Sales/Reports page-এ থাকবে।
Cashier/Manager এই reset করতে পারবে না।

--- Premium UI + Product Picture Update ---
এই update-এ MatrixPOS-এর সব page-এ premium sidebar/topbar UI theme যোগ করা হয়েছে।
Product add/edit করার সময় picture upload option যোগ করা হয়েছে।
Super Admin > Clients page থেকে প্রত্যেক client-এর জন্য Product Picture ON/OFF করা যাবে।
ON থাকলে shop owner/manager product picture add করতে পারবে। OFF থাকলে product form-এ picture upload option দেখা যাবে না।
Image upload folder: uploads/products/ — hosting-এ permission issue হলে এই folder writeable করতে হবে।
Update করার পর অবশ্যই এই link একবার run করবেন: update_database.php

==============================
Premium Dashboard & Reports UI Update
==============================
এই update-এ Dashboard এবং Reports page generated premium UI mockup-এর মতো করা হয়েছে:
- white premium dashboard cards
- graph / sales trend
- terminal-wise chart
- low stock alerts
- recent transactions
- loyalty summary
- report analytics charts
- top selling products

Update করার পরে অবশ্যই browser hard refresh করবেন: Ctrl + F5.
যদি CSS পুরোনো দেখায়, Chrome cache clear করুন।


Owner Bill Delete:
Shop Owner Sales page বা Invoice page থেকে ভুল bill delete করতে পারবে। Delete করলে product stock ফেরত যাবে, customer due/lifetime purchase/points adjust হবে। Cashier/Manager এই option পাবে না।

Forgot Password OTP Update:
- Login page থেকে Forgot password চাপলে account email দিয়ে OTP request করা যাবে।
- Live hosting-এ PHP mail/domain email configure থাকলে OTP email যাবে।
- Local XAMPP-এ mail configured না থাকলে testing-এর জন্য OTP page-এ warning হিসেবে দেখাতে পারে।
- Password change হলে Super Admin notification/logs-এ record থাকবে।

============================================================
MULTI-OUTLET / BRANCH SYSTEM (NEW)
============================================================
1) Shop Owner / Company Manager -> Outlets page থেকে Outlet/Branch তৈরি করুন।
2) Terminals page-এ Outlet select করে সেই Outlet-এর Floor/Counter তৈরি করুন।
3) Staff page থেকে:
   - Company Manager = সব Outlet access
   - Outlet Manager = শুধু assigned Outlet access
   - Cashier = শুধু assigned Floor/Counter access
4) Dashboard, Reports, Sales, Due, Purchase এবং Expenses page-এ Outlet-wise filter/scope থাকবে।
5) Customer profile ও loyalty company-wide shared; Outlet Manager/Cashier-এর sales, due ও purchase history শুধু তার access scope অনুযায়ী দেখাবে।
6) Package-এ Outlet Limit এবং Terminal/Floor Limit আলাদা। Super Admin Clients page থেকে client-wise override করতে পারবে।
7) Plan downgrade হলে extra Outlet/Terminal delete হবে না; auto-disable হবে। Upgrade করলে package-এর limit অনুযায়ী auto-disabled Outlet/Terminal ফিরে আসবে।
8) Existing installation update করলে পুরোনো সব terminal/product automatically "Main Outlet"-এর under-এ চলে যাবে।

UPDATE REQUIRED:
http://localhost/matrixpos-starter/update_database.php
তারপর Ctrl + F5 দিন।
