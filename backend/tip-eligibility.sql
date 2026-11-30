-- Use the full one-second precision of recorded shifts when validating paid service time.
USE SmartDine;
DELIMITER $$
CREATE OR REPLACE TRIGGER trg_tip_alloc_bi BEFORE INSERT ON TIP_ALLOCATION FOR EACH ROW
BEGIN
    DECLARE total DECIMAL(14,2) DEFAULT NULL;
    DECLARE posted DECIMAL(14,2);
    DECLARE starts DATETIME;
    DECLARE ends DATETIME;
    SELECT pool_total,period_start,period_end INTO total,starts,ends FROM TIP_POOL WHERE pool_id=NEW.pool_id FOR UPDATE;
    IF total IS NULL OR NEW.allocated_at<ends THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='The service period must have ended';
    END IF;
    IF NOT EXISTS(SELECT 1 FROM TIME_ENTRY t JOIN SHIFT s ON s.shift_id=t.shift_id
                  WHERE t.employee_id=NEW.employee_id AND s.role_id IN (3,6) AND t.clock_in<ends AND t.clock_out>starts
                  AND TIMESTAMPDIFF(SECOND,t.clock_in,t.clock_out)>60*t.break_minutes) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='No eligible completed service time';
    END IF;
    SELECT COALESCE(SUM(amount),0) INTO posted FROM TIP_ALLOCATION WHERE pool_id=NEW.pool_id;
    IF posted+NEW.amount>total THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Allocation exceeds the tip pool balance';
    END IF;
END$$
DELIMITER ;
