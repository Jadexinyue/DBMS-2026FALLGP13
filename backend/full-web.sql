-- Workspace extensions to the unified restaurant schema.
CREATE TABLE IF NOT EXISTS SmartDineWeb.wait_ticket (
    waitlist_id INT PRIMARY KEY, request_id CHAR(36) CHARACTER SET ascii UNIQUE NOT NULL,
    owner_hash CHAR(64) CHARACTER SET ascii NOT NULL,
    FOREIGN KEY (waitlist_id) REFERENCES SmartDine.WAITLIST_ENTRY(waitlist_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS SmartDineWeb.walkin (
    request_id CHAR(36) CHARACTER SET ascii PRIMARY KEY, session_id INT NOT NULL UNIQUE,
    FOREIGN KEY (session_id) REFERENCES SmartDine.DINING_SESSION(session_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS SmartDineWeb.staff_request (
    request_id INT AUTO_INCREMENT PRIMARY KEY, employee_id INT NOT NULL, kind VARCHAR(40) NOT NULL,
    subject VARCHAR(160) NOT NULL, detail VARCHAR(1000) NOT NULL, menu_item_id INT NULL,
    target_availability VARCHAR(20) NULL, status ENUM('Pending','Approved','Declined') NOT NULL DEFAULT 'Pending',
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, reviewed_by INT NULL, reviewed_at DATETIME NULL,
    FOREIGN KEY (employee_id) REFERENCES SmartDine.EMPLOYEE(employee_id),
    FOREIGN KEY (reviewed_by) REFERENCES SmartDine.EMPLOYEE(employee_id),
    FOREIGN KEY (menu_item_id) REFERENCES SmartDine.MENU_ITEM(menu_item_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS SmartDineWeb.review_reply (
    review_id INT PRIMARY KEY, employee_id INT NOT NULL, reply VARCHAR(2000) NOT NULL, replied_at DATETIME NOT NULL,
    FOREIGN KEY (review_id) REFERENCES SmartDine.REVIEW(review_id),
    FOREIGN KEY (employee_id) REFERENCES SmartDine.EMPLOYEE(employee_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS SmartDineWeb.expense (
    expense_id INT AUTO_INCREMENT PRIMARY KEY, request_id CHAR(36) CHARACTER SET ascii NOT NULL UNIQUE,
    expense_date DATE NOT NULL, description VARCHAR(200) NOT NULL, amount DECIMAL(12,2) NOT NULL CHECK(amount>0),
    employee_id INT NOT NULL, FOREIGN KEY(employee_id) REFERENCES SmartDine.EMPLOYEE(employee_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS SmartDineWeb.tip_basis (
    allocation_id INT PRIMARY KEY, weighted_minutes DECIMAL(18,6) NOT NULL, total_minutes DECIMAL(18,6) NOT NULL,
    pool_remainder DECIMAL(14,2) NOT NULL, FOREIGN KEY(allocation_id) REFERENCES SmartDine.TIP_ALLOCATION(allocation_id)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS SmartDineWeb.booking_slot (
    service_time TIME PRIMARY KEY, capacity INT NOT NULL CHECK(capacity>=0)
) ENGINE=InnoDB;
INSERT IGNORE INTO SmartDineWeb.booking_slot VALUES ('12:00',40),('13:00',40),('14:00',40),('18:00',40),('19:00',40),('20:00',40);
GRANT SELECT,INSERT ON SmartDineWeb.wait_ticket TO 'sd_guest'@'localhost';
GRANT SELECT,INSERT ON SmartDineWeb.walkin TO 'sd_host'@'localhost';
GRANT SELECT,INSERT ON SmartDineWeb.qr_submission TO 'sd_service'@'localhost';
GRANT SELECT ON SmartDineWeb.booking_slot TO 'sd_guest'@'localhost';
GRANT SELECT,INSERT,UPDATE(capacity) ON SmartDineWeb.booking_slot TO 'sd_manager'@'localhost';
GRANT SELECT,INSERT ON SmartDineWeb.staff_request TO 'sd_staff'@'localhost','sd_kitchen'@'localhost';
GRANT SELECT,UPDATE(status,reviewed_by,reviewed_at) ON SmartDineWeb.staff_request TO 'sd_manager'@'localhost';
GRANT SELECT,INSERT,UPDATE ON SmartDineWeb.review_reply TO 'sd_manager'@'localhost';
GRANT SELECT ON SmartDineWeb.review_reply TO 'sd_guest'@'localhost';
GRANT SELECT,INSERT ON SmartDineWeb.expense TO 'sd_manager'@'localhost';
GRANT SELECT,INSERT ON SmartDineWeb.tip_basis TO 'sd_manager'@'localhost';
GRANT SELECT,INSERT,DELETE ON SmartDineWeb.kitchen_assignment TO 'sd_manager'@'localhost';
GRANT UPDATE(order_status) ON SmartDine.`ORDER` TO 'sd_host'@'localhost';
GRANT SELECT(sub_order_id,order_id) ON SmartDine.SUB_ORDER TO 'sd_host'@'localhost';
GRANT SELECT(sub_order_id,item_status) ON SmartDine.ORDER_ITEM TO 'sd_host'@'localhost';
GRANT SELECT(menu_item_id,item_name) ON SmartDine.MENU_ITEM TO 'sd_checkout'@'localhost';
GRANT UPDATE(capacity) ON SmartDine.RESTAURANT_TABLE TO 'sd_manager'@'localhost';
GRANT UPDATE(category_id,station_id,item_name,item_image) ON SmartDine.MENU_ITEM TO 'sd_manager'@'localhost';
GRANT INSERT(station_name,station_status) ON SmartDine.PREP_STATION TO 'sd_manager'@'localhost';
GRANT UPDATE(shift_status) ON SmartDine.SHIFT TO 'sd_staff'@'localhost';
