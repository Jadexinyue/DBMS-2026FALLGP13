-- Apply after reservation-web.sql. The 27 November business tables and triggers remain authoritative.
CREATE TABLE IF NOT EXISTS SmartDineWeb.qr_submission (
    sub_order_id INT PRIMARY KEY,
    request_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    FOREIGN KEY (sub_order_id) REFERENCES SmartDine.SUB_ORDER (sub_order_id)
) ENGINE=InnoDB;
GRANT SELECT, INSERT ON SmartDineWeb.qr_submission TO 'sd_guest'@'localhost';

CREATE TABLE IF NOT EXISTS SmartDineWeb.kitchen_assignment (
    employee_id INT NOT NULL,
    station_id INT NOT NULL,
    PRIMARY KEY (employee_id, station_id),
    FOREIGN KEY (employee_id) REFERENCES SmartDine.EMPLOYEE (employee_id),
    FOREIGN KEY (station_id) REFERENCES SmartDine.PREP_STATION (station_id)
) ENGINE=InnoDB;
GRANT SELECT ON SmartDineWeb.kitchen_assignment TO 'sd_kitchen'@'localhost';
