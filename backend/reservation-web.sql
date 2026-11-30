-- Install after the four 27 November scripts. Keep the group's schema intact.
CREATE DATABASE IF NOT EXISTS SmartDineWeb CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS SmartDineWeb.reservation_contact (
    reservation_id INT PRIMARY KEY,
    contact_phone VARCHAR(32) NOT NULL,
    request_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    FOREIGN KEY (reservation_id) REFERENCES SmartDine.RESERVATION (reservation_id)
) ENGINE=InnoDB;
GRANT SELECT, INSERT ON SmartDineWeb.reservation_contact TO 'sd_guest'@'localhost';
GRANT SELECT ON SmartDineWeb.reservation_contact TO 'sd_host'@'localhost';
