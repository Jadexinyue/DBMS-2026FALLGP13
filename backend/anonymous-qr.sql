-- MariaDB. Permit a seated walk-in without an account to order via their bound table.
-- Keep the unified checks on the open order, active visit, linked accounts and staff.
USE SmartDine;
DELIMITER $$
CREATE OR REPLACE TRIGGER trg_sub_bi BEFORE INSERT ON SUB_ORDER FOR EACH ROW
BEGIN
    DECLARE bill_status VARCHAR(20) DEFAULT NULL;
    DECLARE visit_status VARCHAR(20);
    DECLARE customer_key INT;
    DECLARE actor_status VARCHAR(20);
    SELECT o.order_status,d.session_status,d.customer_id INTO bill_status,visit_status,customer_key
      FROM `ORDER` o JOIN DINING_SESSION d ON d.session_id=o.session_id WHERE o.order_id=NEW.order_id FOR UPDATE;
    IF bill_status IS NULL OR bill_status <> 'Open' OR visit_status <> 'Active' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='An open order and an active visit are required';
    END IF;
    IF NEW.channel='QR_Code' AND customer_key IS NOT NULL THEN
        IF EXISTS(SELECT 1 FROM CUSTOMER c JOIN USER_ACCOUNT a ON a.account_id=c.account_id
                  WHERE c.customer_id=customer_key AND a.account_status<>'ACTIVE') THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Linked customer account is inactive';
        END IF;
    ELSEIF NEW.channel='Staff_POS' THEN
        SELECT employment_status INTO actor_status FROM EMPLOYEE WHERE employee_id=NEW.employee_id;
        IF actor_status IS NULL OR actor_status<>'Active' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Staff POS requires an active employee';
        END IF;
    END IF;
END$$
DELIMITER ;
