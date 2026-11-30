-- Only repair generated titles with a verifiable prior driver suffix.
-- No service membership, contract, financial document or historical transition is changed.
UPDATE services sv
JOIN drivers current_driver ON current_driver.id=sv.driver_id AND current_driver.agency_id=sv.agency_id
JOIN driver_changes dc ON dc.service_id=sv.id AND dc.agency_id=sv.agency_id
 AND dc.new_driver_id=sv.driver_id AND dc.status='approved' AND dc.partial_transfer=0
JOIN drivers previous_driver ON previous_driver.id=dc.old_driver_id AND previous_driver.agency_id=sv.agency_id
SET sv.title=LEFT(CONCAT(
 LEFT(sv.title,CHAR_LENGTH(sv.title)-CHAR_LENGTH(CONCAT(' - ',TRIM(CONCAT_WS(' ',previous_driver.first_name,previous_driver.last_name))))),
 ' - ',TRIM(CONCAT_WS(' ',current_driver.first_name,current_driver.last_name))),200)
WHERE sv.is_active=1
 AND dc.id=(SELECT MAX(dc2.id) FROM driver_changes dc2
   WHERE dc2.agency_id=sv.agency_id AND dc2.service_id=sv.id AND dc2.status='approved' AND dc2.partial_transfer=0)
 AND dc.old_driver_id<>dc.new_driver_id
 AND TRIM(CONCAT_WS(' ',previous_driver.first_name,previous_driver.last_name))<>''
 AND TRIM(CONCAT_WS(' ',current_driver.first_name,current_driver.last_name))<>''
 AND RIGHT(sv.title,CHAR_LENGTH(CONCAT(' - ',TRIM(CONCAT_WS(' ',previous_driver.first_name,previous_driver.last_name)))))
   =CONCAT(' - ',TRIM(CONCAT_WS(' ',previous_driver.first_name,previous_driver.last_name)));
