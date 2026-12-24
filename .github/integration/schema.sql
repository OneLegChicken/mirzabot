CREATE TABLE config (scope VARCHAR(32), name VARCHAR(64), value TEXT, PRIMARY KEY(scope,name));
INSERT INTO config VALUES ('pay','digipaycredit_status','on'),('pay','digipaycredit_qr_file_id','fake-photo'),
 ('pay','digipaycredit_fee_percent','2.5'),('setting','keyboardmain','{"keyboard":[]}'),
 ('setting','status_keyboard_config','0'),('setting','Channel_Report',''),('setting','scorestatus','0');
CREATE TABLE user (id INT PRIMARY KEY, User_Status VARCHAR(32) DEFAULT 'Active', username VARCHAR(32), Balance INT DEFAULT 0, agent VARCHAR(5) DEFAULT 'f',
 number VARCHAR(16) DEFAULT '', step VARCHAR(64), Processing_value TEXT, Processing_value_one TEXT,
 Processing_value_tow TEXT, Processing_value_four TEXT);
INSERT INTO user (id,username) VALUES (101,'buyer'),(202,'reviewer');
CREATE TABLE admin (id_admin INT);
INSERT INTO admin VALUES (202);
CREATE TABLE affiliates (status_commission VARCHAR(8));
INSERT INTO affiliates VALUES ('off');
CREATE TABLE marzban_panel (name_panel VARCHAR(32), type VARCHAR(32), url_panel TEXT, password_panel TEXT,
 subvip TEXT, sublink TEXT, config TEXT, MethodUsername TEXT);
INSERT INTO marzban_panel VALUES ('local','nodex','http://127.0.0.1:8089','fake-key','onsubvip','onsublink','onconfig','numericIdRandom');
CREATE TABLE product (Location TEXT, name_product TEXT, code_product TEXT, inbounds TEXT);
INSERT INTO product VALUES ('local','Sample','fixture','[7,9]');
CREATE TABLE invoice (id_invoice INT PRIMARY KEY, id_payment VARCHAR(20), id_user INT, Status VARCHAR(32),
 username TEXT, Service_location TEXT, name_product TEXT, price_product INT, discount_code TEXT,
 Volume INT, Service_time INT, subscription_token VARCHAR(32));
CREATE TABLE service_other (id_payment VARCHAR(20), id_user INT);
CREATE TABLE payment_report (id INT PRIMARY KEY, id_user INT, id_order VARCHAR(20) UNIQUE,
 price INT, fee_amount INT, gross_amount INT, Payment_Method VARCHAR(32), payment_Status VARCHAR(32),
 checkout_url TEXT, order_type VARCHAR(32), id_invoice TEXT, receipt_file_id TEXT, receipt_file_unique_id TEXT, at_updated TEXT,
 dec_not_confirmed TEXT, fulfillment_status VARCHAR(32), delivery_updated_at BIGINT, delivery_reason TEXT,
 delivery_wallet_delta INT, delivery_invoice_id INT, delivery_target_id INT, delivery_order_amount INT, bottype TEXT,
 receipt_risk VARCHAR(24) NULL,
        receipt_scan TEXT NULL,
        receipt_ref CHAR(64) NULL,
        receipt_hash CHAR(16) NULL,
        receipt_origin VARCHAR(16) NULL,
 receipt_review VARCHAR(16) NULL,
 receipt_auto_at BIGINT NULL,
 receipt_credit BIGINT NOT NULL DEFAULT 0,
 receipt_reversed BIGINT NULL,
 receipt_suspended BIGINT NULL,
 receipt_blocked BIGINT NULL);
CREATE TABLE payment_receipt_photo (photo_key BINARY(32), payment_id INT, PRIMARY KEY(photo_key,payment_id));
CREATE TABLE digipay_verified_transaction (merchant_reference VARCHAR(128) PRIMARY KEY,
 payment_id INT UNIQUE, verified_by VARCHAR(32), verified_at BIGINT);
