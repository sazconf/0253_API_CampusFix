CREATE TRIGGER trg_complaints_creator_xor_bu
BEFORE UPDATE ON complaints
FOR EACH ROW
BEGIN
    IF (NEW.reporter_id IS NULL AND NEW.created_by_admin_id IS NULL)
       OR (NEW.reporter_id IS NOT NULL AND NEW.created_by_admin_id IS NOT NULL) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Complaint must have exactly one creator: either reporter_id or created_by_admin_id.';
    END IF;
END
