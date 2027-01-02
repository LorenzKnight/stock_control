CREATE TABLE IF NOT EXISTS users (
	user_id SERIAL PRIMARY KEY,
	parent_user INTEGER NULL,
	name VARCHAR(255) NULL,
	surname VARCHAR(255) NULL,
	email VARCHAR(255) NULL,
	country_code VARCHAR(10) NULL,
	phone VARCHAR(20) NULL,
	username VARCHAR(255) NULL,
	password VARCHAR(255) NULL,
	gdpr INTEGER DEFAULT 0,
  	terms INTEGER DEFAULT 0,
	image VARCHAR(255) NULL,
	verified INTEGER NULL,
	birthday TIMESTAMP NULL,
	signup_date TIMESTAMP NULL,
	rank INTEGER NULL,
	company_id INTEGER NULL,
	package_id INTEGER NULL,
	status INTEGER NULL,
	status_by_admin INTEGER NULL
);

-- INSERT INTO users (parent_user, name, surname, email, phone, username, password, image, verified, birthday, signup_date, company_id, package_id, status)
-- VALUES (null, 'Lorenz', 'Knight', 'lorenz.knight@gmail.com', 763199480, 'lorenz_knight', 123456, 'profile_user_1_1742243935.jpg', 0, '1984-09-03 00:00:00', '2022-10-18 00:00:00', null, 3, 1),
-- 	(1, 'Joel', 'Knight', 'joel.knight@gmail.com', null, 'joel_knight', 123456, null, 0, '1984-09-03 00:00:00', '2022-10-18 00:00:00', 1, null, 1),
-- 	(1, 'Shael', 'Knight', 'shael.knight@gmail.com', null, 'shael_knight', 123456, 'perfil.png', 0, '1984-09-03 00:00:00', '2022-10-18 00:00:00', 1, null, 1),
-- 	(1, 'John', 'Doe', 'john.doe@gmail.com', null, 'john_doe', 123456, null, 0, '1984-09-03 00:00:00', '2022-10-18 00:00:00', 1, null, 1),
-- 	(1, 'Lorenzo', 'Knight', 'lorenzo.knight@gmail.com', 763199480, 'john_doe', 123456, null, 0, '1984-09-03 00:00:00', '2022-10-18 00:00:00', 1, null, 1);

CREATE TABLE IF NOT EXISTS user_tokens (
    token_id SERIAL PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(user_id) ON DELETE CASCADE,
    token TEXT NOT NULL,
	refresh_token TEXT NULL,
    status VARCHAR(20) DEFAULT 'active',  -- active | revoked | expired
	ip_address VARCHAR(45) NULL,
	device_type VARCHAR(100) NULL,
	device_name VARCHAR(150) NULL,
	location VARCHAR(150) NULL,
    created_at TIMESTAMP DEFAULT NOW(),
    expires_at TIMESTAMP DEFAULT (NOW() + INTERVAL '1 day'),  -- access token
	refresh_expires_at TIMESTAMP DEFAULT (NOW() + INTERVAL '30 days')
);

CREATE TABLE IF NOT EXISTS packages (
	package_id SERIAL PRIMARY KEY,
	package_name VARCHAR(255) NULL,
	package_image VARCHAR(255) NULL,
	pack_color VARCHAR(10) NULL,
	package_description INTEGER NULL,
	package_price INTEGER NULL,
	members_limit INTEGER NULL, -- Límite de miembros
	admins_limit INTEGER NULL, -- Límite de administradores
	branch_affiliate_limit INTEGER NULL, -- Límite de sucursales afiliadas
	products_limit INTEGER NULL, -- Límite de productos
	package_duration INTEGER NULL, -- Duración en dias
	package_status INTEGER NULL, -- 0: Inactivo, 1: Activo
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- INSERT INTO packages (
--   package_name, package_image, pack_color, package_description, package_price, members_limit, admins_limit, branch_affiliate_limit, products_limit, package_duration, package_status
-- ) VALUES 
-- ('Try Pack', 'try-pack.png', '#00ccff', 1,
--  NULL, 1, 0, 1, 50, 30, 1),

-- ('Starter', 'starter-pack.png', '#00aeff', 2,
--  15, 1, 1, 1, 100, NULL, 1),

-- ('Basic', 'pack-basic.png', '#00c0b6', 3,
--  25, 5, 1, 1, 250, NULL, 1),

-- ('Business', 'pack-business.png', '#772cd3', 4,
--  40, 10, 2, 2, 500, NULL, 1),

-- ('Growth', 'pack-growth.png', '#4201b9', 5, 
--  60, 20, 3, 3, 1000, NULL, 1),

-- ('Scale', 'pack-scale.png', '#d45201', 6,
--  85, 35, 4, 4, 2500, NULL, 1),

-- ('Enterprise', 'pack-enterprise.png', '#aa2200', 7,
--  200, 40, 5, 5, NULL, NULL, 1);

CREATE TABLE IF NOT EXISTS subscriptions (
	subsc_id SERIAL PRIMARY KEY,
	user_id INTEGER NULL,
	package_id INTEGER NULL,
	stripe_subscription_id VARCHAR(100) NULL,
	estimated_cost INTEGER NULL,
	subscription_date TIMESTAMP NULL,
	expiration_date TIMESTAMP NULL
);

CREATE TABLE IF NOT EXISTS activity_history (
	history_id SERIAL PRIMARY KEY,
	user_id INT NOT NULL,
	action_type VARCHAR(50) NOT NULL, -- Ej: 'subscription_upgrade', 'user_create', 'company_update', etc.
	action_description TEXT,          -- Texto libre con el detalle de lo que ocurrió
	related_table VARCHAR(50),        -- Opcional: nombre de la tabla relacionada (ej. 'subscriptions', 'users')
	related_id INT,                   -- Opcional: ID del registro afectado
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS companies (
	company_id SERIAL PRIMARY KEY,
	user_id INT NOT NULL,
	company_type INTEGER NULL,
	company_name VARCHAR(255) NULL,
	organization_no INTEGER NULL,
	company_address VARCHAR(255) NULL,
	country_code VARCHAR(10) NULL,
	company_phone VARCHAR(20) NULL,
	company_logo VARCHAR(255) NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- INSERT INTO companies (user_id, company_type, company_name, organization_no, company_address, company_phone, company_logo, created_at)
-- VALUES (1, null, 'My Company', 1234123, 'Siriusgatan 102', 'SE|+46', '+46 763199480', 'logo_user_1_1742063586.png', '2025-03-14 15:06:38.783');

CREATE TABLE IF NOT EXISTS product_type (
	product_type_id SERIAL PRIMARY KEY,
	product_type_name VARCHAR(255) NULL,
	company_id INTEGER NULL,
	user_id INT NOT NULL,
	create_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS products (
	product_id SERIAL PRIMARY KEY,
	company_id INTEGER NULL,
	created_by INT NOT NULL,
	sale_unit_type INTEGER NULL,
	units_per_pack INTEGER NULL,
	product_image VARCHAR(255) NULL,
	product_name VARCHAR(255) NULL,
	hs_code VARCHAR(50) NULL,
	product_type INTEGER NULL,
	product_mark INTEGER NULL,
	product_model INTEGER NULL,
	product_sub_model INTEGER NULL,
	product_year INTEGER NULL,
	description TEXT NULL,
	currency VARCHAR(10) NULL,
	price INTEGER NULL,
	purpose INTEGER NULL,
	quantity INTEGER NULL,
	min_quantity INTEGER NULL,
	weight_per_unit NUMERIC(10,3) NULL,
	total_weight NUMERIC(10,3) NULL,
	status INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS category (
	user_id INT NOT NULL,
	category_id SERIAL PRIMARY KEY,
	company_id INTEGER NULL,
	create_by INTEGER NULL,
	category_name VARCHAR(255) NULL,
	cat_parent_sub INTEGER NULL,
	sub_parent INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- store slots for products in the warehouse
CREATE TABLE IF NOT EXISTS slot (
	slot_id SERIAL PRIMARY KEY,
	company_id INTEGER NULL,
	slot_name VARCHAR(255) NULL,
	slot_description TEXT NULL,
	max_capacity INTEGER NULL,
	current_capacity INTEGER NULL,
	status INTEGER NULL,
	created_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS storage (
	storage_id SERIAL PRIMARY KEY,
	company_id INTEGER NULL,
	slot_id INTEGER NULL,
	product_id INTEGER NULL,
	quantity INTEGER NULL,
	created_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- customers table to store customer information, including references and document details for credit sales
CREATE TABLE IF NOT EXISTS customers (
	customer_id SERIAL PRIMARY KEY,
	company_id INTEGER NULL,
	customer_name VARCHAR(255) NULL,
	customer_surname VARCHAR(255) NULL,
	customer_image VARCHAR(255) NULL,
	customer_email VARCHAR(255) NULL,
	cu_country_code VARCHAR(10) NULL,
	customer_phone VARCHAR(20) NULL,
	customer_address VARCHAR(255) NULL,
	customer_birthday TIMESTAMP NULL,
	customer_document_type INTEGER NULL,
	customer_document_no VARCHAR(20) NULL,
	marital_status INTEGER NULL,
	references_1 VARCHAR(255) NULL,
	r1_country_code VARCHAR(10) NULL,
	references_1_phone VARCHAR(20) NULL,
	references_2 VARCHAR(255) NULL,
	r2_country_code VARCHAR(10) NULL,
	references_2_phone VARCHAR(20) NULL,
	customer_type INTEGER NULL,
	customer_status INTEGER NULL,
	create_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS customers_doc (
	doc_id SERIAL PRIMARY KEY,
	customer_id INTEGER NULL,
	document_img VARCHAR(20) NULL,
	create_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS sales (
	sales_id SERIAL PRIMARY KEY,
	ord_no INTEGER NULL,
	customer_id INTEGER NULL,
	company_id INTEGER NULL,
	currency VARCHAR(10) NULL,
	price_sum NUMERIC(10,2) NULL,
	Initial NUMERIC(10,2) NULL,
	delivery_date TIMESTAMP NULL,
	remaining NUMERIC(10,2) NULL,
	interest_type INTEGER NULL,
	interest INTEGER NULL,
	installments_month INTEGER NULL,
	no_installments INTEGER NULL,
	payment_date TIMESTAMP NULL,
	due NUMERIC(10,2) NULL,
	status INTEGER NULL,
	create_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- INSERT INTO sales (ord_no, customer_id, price_sum, Initial, delivery_date, remaining, interest, installments_month, no_installments, payment_date, due, status, create_by, created_at)
-- VALUES (10001, 4, 1000, 200, '2025-03-14 15:06:38.783', 800, 5, 12, 10, '2025-03-14 15:06:38.783', 141.66, 0, 1, '2025-03-14 15:06:38.783'),
-- 	   (10002, 2, 2000, 400, '2025-03-14 15:06:38.783', 1600, 5, 12, 10, '2025-03-14 15:06:38.783', 282, 0, 1, '2025-03-14 15:06:38.783');

CREATE TABLE IF NOT EXISTS purchased_products (
	purchase_id SERIAL PRIMARY KEY,
	sales_id INTEGER NULL,
	customer_id INTEGER NULL,
	product_id INTEGER NULL,
	quantity INTEGER NULL,
	price NUMERIC(10,2) NULL,
	discount NUMERIC(10,2) NULL,
	total NUMERIC(10,2) NULL,
	create_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- INSERT INTO purchased_products (sales_id, customer_id, product_id, quantity, price, discount, total, create_by, created_at)
-- VALUES (1, 4, 6, 1, 3000, 0, 3000, 1, '2025-03-14 15:06:38.783'),
-- 	   (1, 4, 4, 1, 1000, 0, 1000, 1, '2025-03-14 15:06:38.783');

CREATE TABLE IF NOT EXISTS payments (
	payment_id SERIAL PRIMARY KEY,
	company_id INTEGER NULL,
	ord_no INTEGER NULL,
	payment_no INTEGER NULL,
	sales_id INTEGER NULL,
	customer_id INTEGER NULL,
	person_who_paid VARCHAR(255) NULL,
	payer_document_type INTEGER NULL,
	payer_document_no VARCHAR(20) NULL,
	payer_phone VARCHAR(20) NULL,
	customer_email VARCHAR(255) NULL,
	currency VARCHAR(10) NULL,
	payment_method INTEGER NULL,
	amount NUMERIC(10,2) NULL,
	interest NUMERIC(10,2) NULL,
	installments_month INTEGER NULL,
	no_installments INTEGER NULL,	
	payment_date TIMESTAMP NULL,
	due NUMERIC(10,2) NULL,
	status INTEGER NULL,
	created_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS interest_earnings (
	earnings_id SERIAL PRIMARY KEY,
	sales_id INTEGER NULL,
	payment_id INTEGER NULL,
	customer_id INTEGER NULL,
	payment_no INTEGER NULL,
	ord_no INTEGER NULL,
	currency VARCHAR(10) NULL,
	interest NUMERIC(10,2) NULL,
	installments_month INTEGER NULL,
	no_installments INTEGER NULL,
	payment_date TIMESTAMP NULL,
	initial_debt NUMERIC(10,2) NULL,
	created_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS roles (
	role_id SERIAL PRIMARY KEY,
	role_name VARCHAR(50) NULL
);

-- INSERT INTO roles (role_id, role_name) VALUES
-- (1, 'Creator'),
-- (2, 'Owner'),
-- (3, 'Super Admin'),
-- (4, 'Administrator'),
-- (5, 'Manager'),
-- (6, 'Supervisor'),
-- (7, 'Operator'),
-- (8, 'Viewer');

CREATE TABLE IF NOT EXISTS permissions (
	permission_id SERIAL PRIMARY KEY,
	permission_name VARCHAR(50) NULL,
	description VARCHAR(255) NULL
);

-- INSERT INTO permissions (permission_id, permission_name, description) VALUES
-- (1, 'root_access', 'Can manage all aspects of the system'),
-- (2, 'system_admin', 'Can manage internal admin settings'),
-- (3, 'platform_admin', 'Can export reports'),
-- (4, 'ops_controller', 'Can delete records'),
-- (5, 'data_controller', 'Can manage user accounts'),
-- (6, 'data_handler', 'Can edit product info'),
-- (7, 'process_handler', 'Can create records'),
-- (8, 'sales_handler', 'Can manage sales and clients services'),
-- (9, 'read_advanced', 'Can view the dashboard'),
-- (10, 'read_only', 'Can create production records');

CREATE TABLE IF NOT EXISTS role_permissions (
	role_permission_id SERIAL PRIMARY KEY,
	role_id INTEGER NULL,
	permission_id INTEGER NULL
);

-- -- Creator: acceso total
-- INSERT INTO role_permissions (role_id, permission_id) VALUES
-- (1, 1),  -- root_access
-- (1, 2),  -- system_admin
-- (1, 3),  -- platform_admin
-- (1, 4),  -- ops_controller
-- (1, 5),  -- data_controller
-- (1, 6),  -- data_handler
-- (1, 7),  -- process_handler
-- (1, 8),  -- sales_handler
-- (1, 9),  -- read_advanced
-- (1, 10); -- read_only

-- -- Owner: acceso casi completo (excepto root_access)
-- INSERT INTO role_permissions (role_id, permission_id) VALUES
-- (2, 2),  -- system_admin
-- (2, 3),  -- platform_admin
-- (2, 4),  -- ops_controller
-- (2, 5),  -- data_controller
-- (2, 6),  -- data_handler
-- (2, 7),  -- process_handler
-- (2, 8),  -- sales_handler
-- (2, 9),  -- read_advanced
-- (2, 10); -- read_only

-- -- Super Admin
-- INSERT INTO role_permissions (role_id, permission_id) VALUES
-- (3, 3),  -- platform_admin
-- (3, 4),  -- ops_controller
-- (3, 5),  -- data_controller
-- (3, 6),  -- data_handler
-- (3, 7),  -- process_handler
-- (3, 8),  -- sales_handler
-- (3, 9),  -- read_advanced
-- (3, 10); -- read_only

-- -- Administrator
-- INSERT INTO role_permissions (role_id, permission_id) VALUES
-- (4, 4),  -- ops_controller
-- (4, 5),  -- data_controller
-- (4, 6),  -- data_handler
-- (4, 7),  -- process_handler
-- (4, 8),  -- sales_handler
-- (4, 9),  -- read_advanced
-- (4, 10); -- read_only

-- -- Manager
-- INSERT INTO role_permissions (role_id, permission_id) VALUES
-- (5, 6),  -- data_handler
-- (5, 7),  -- process_handler
-- (5, 8),  -- sales_handler
-- (5, 9),  -- read_advanced
-- (5, 10); -- read_only

-- -- Supervisor
-- INSERT INTO role_permissions (role_id, permission_id) VALUES
-- (6, 6),  -- data_handler
-- (6, 7),  -- process_handler
-- (6, 8),  -- sales_handler
-- (6, 9),  -- read_advanced
-- (6, 10); -- read_only

-- -- Operator
-- INSERT INTO role_permissions (role_id, permission_id) VALUES
-- (7, 8),  -- sales_handler
-- (7, 9),  -- read_advanced
-- (7, 10); -- read_only

-- -- Viewer
-- INSERT INTO role_permissions (role_id, permission_id) VALUES
-- (8, 9);  -- read_advanced

CREATE TABLE IF NOT EXISTS notifications (
	notification_id SERIAL PRIMARY KEY,
	from_user_id INTEGER NULL,
	to_user_id INTEGER NULL, -- Usuario al que va dirigida la notificación
	notification_type VARCHAR(50) NULL, -- Ej: 'message', 'alert', 'reminder'
	notification_content TEXT NULL,
	notification_link VARCHAR(255) NULL, -- Enlace relacionado con la notificación
	handled INTEGER DEFAULT 0, -- 0: No manejada, 1: Manejada
	is_read INTEGER DEFAULT 0, -- 0: No leído, 1: Leído
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- CHAT STRUCTURE
CREATE TABLE IF NOT EXISTS chats (
	chat_id SERIAL PRIMARY KEY,
	chat_type VARCHAR(20) NOT NULL DEFAULT 'direct', -- direct | group
	created_at TIMESTAMP NOT NULL DEFAULT NOW(),
	updated_at TIMESTAMP NULL
);

CREATE TABLE IF NOT EXISTS chat_participants (
	chat_p_id SERIAL PRIMARY KEY,
	chat_id INT NOT NULL,
	user_id INT NOT NULL,
	joined_at TIMESTAMP NOT NULL DEFAULT NOW(),
	last_read_at TIMESTAMP NULL,
	CONSTRAINT fk_cp_chat
		FOREIGN KEY (chat_id) REFERENCES chats(chat_id)
		ON DELETE CASCADE,
	CONSTRAINT fk_cp_user
		FOREIGN KEY (user_id) REFERENCES users(user_id)
		ON DELETE CASCADE,
	UNIQUE (chat_id, user_id)
);

CREATE TABLE IF NOT EXISTS chat_messages (
	message_id SERIAL PRIMARY KEY,
	chat_id INT NOT NULL,
	from_user_id INT NOT NULL,
	message TEXT NOT NULL,
	message_type VARCHAR(20) DEFAULT 'text', -- text | image | system
	created_at TIMESTAMP NOT NULL DEFAULT NOW(),
	CONSTRAINT fk_msg_chat
		FOREIGN KEY (chat_id) REFERENCES chats(chat_id)
		ON DELETE CASCADE,
	CONSTRAINT fk_msg_user
		FOREIGN KEY (from_user_id) REFERENCES users(user_id)
		ON DELETE CASCADE
);
-- END CHAT STRUCTURE


CREATE TABLE IF NOT EXISTS push_subscriptions (
	subscription_id SERIAL PRIMARY KEY,
	user_id INTEGER NULL REFERENCES users(user_id) ON DELETE CASCADE,
	endpoint TEXT NOT NULL,
	p256dh TEXT NOT NULL,
	auth TEXT NOT NULL,
	device_type VARCHAR(100) NULL,      -- mobile | desktop
	device_name VARCHAR(255) NULL,     -- iPhone, Chrome, Edge, etc
	user_agent TEXT NULL,
	is_active INTEGER NULL,
	created_at TIMESTAMP DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS shippings (
	shippings_id SERIAL PRIMARY KEY,
	shipping_no VARCHAR(30) NULL,
	company_id INTEGER NULL,
	shipping_img VARCHAR(255) NULL,
	shipping_method INTEGER NULL,
	destination VARCHAR(255) NULL,
	delivery_date TIMESTAMP NULL,
	description TEXT NULL,
	status INTEGER NULL,
	create_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS loads (
	load_id SERIAL PRIMARY KEY,
	shippings_id INTEGER NULL,
	customer_id INTEGER NULL,
	company_id INTEGER NULL,
	load_no VARCHAR(30) NULL,
	from_currency VARCHAR(10) NULL,
	price_per_kg NUMERIC(10,2) NULL,
	total_kg NUMERIC(10,3) NULL,
	price_sum NUMERIC(10,2) NULL,
	taxes NUMERIC(10,2) NULL,
	discount NUMERIC(10,2) NULL,
	price_total NUMERIC(10,2) NULL,
	to_currency VARCHAR(10) NULL,
	price_total_exchanged NUMERIC(10,2) NULL,
	destination VARCHAR(255) NULL,
	comment TEXT NULL,
	status INTEGER NULL,
	create_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS loaded_products (
	loaded_products_id SERIAL PRIMARY KEY,
	load_id INTEGER NULL,
	product_id INTEGER NULL,
	quantity INTEGER NULL,
	total_kg NUMERIC(10,3) NULL,
	from_currency VARCHAR(10) NULL,
	total_kg_price NUMERIC(10,2) NULL,
	to_currency VARCHAR(10) NULL,
	total_price_exchanged NUMERIC(10,2) NULL,
	create_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS shipping_tracking (
    tracking_id SERIAL PRIMARY KEY,
    shipping_id INTEGER NULL,
    checkpoint_name VARCHAR(255),
    status VARCHAR(100),
    scanned_by INTEGER NULL,
    latitude DECIMAL(10,6),
    longitude DECIMAL(10,6),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);


CREATE TABLE IF NOT EXISTS settings (
	settings_id SERIAL PRIMARY KEY,
	company_id INTEGER NULL,
	company_currency VARCHAR(50) NULL,
	shipping_kg_price NUMERIC(10,2) NULL,
	created_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS access_rights (
	access_right_id SERIAL PRIMARY KEY,
	user_id INTEGER NULL,
	role_id INTEGER NULL,
	access_name VARCHAR(50) NULL,
	can_access INTEGER DEFAULT 0,
	create_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS service_rights (
	right_id SERIAL PRIMARY KEY,
	user_id INTEGER NULL,
	service_name VARCHAR(50) NULL,
	can_access INTEGER DEFAULT 0,
	create_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS extra_services (
	service_id SERIAL PRIMARY KEY,
	user_id INTEGER NULL,
	service_name VARCHAR(50) NULL,
	service_price INTEGER NULL,
	status INTEGER NULL,
	create_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS user_onboarding (
    user_id INT PRIMARY KEY,
    company BOOLEAN DEFAULT FALSE,
    product BOOLEAN DEFAULT FALSE,
    client BOOLEAN DEFAULT FALSE,
    sale BOOLEAN DEFAULT FALSE,
	company_reward_seen BOOLEAN NOT NULL DEFAULT FALSE,
	product_reward_seen BOOLEAN NOT NULL DEFAULT FALSE,
	client_reward_seen BOOLEAN NOT NULL DEFAULT FALSE,
	sale_reward_seen BOOLEAN NOT NULL DEFAULT FALSE,
    onboarding_completed BOOLEAN DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);


-- AI SALES MODULE
-- Companies discovered manually or by AI
CREATE TABLE IF NOT EXISTS sales_companies (
	sales_company_id SERIAL PRIMARY KEY,
	company_name VARCHAR(255) NOT NULL,
	website VARCHAR(500) NULL,
	domain VARCHAR(255) NULL,
	market VARCHAR(20) NULL, -- LATAM | SWEDEN | OTHER
	country VARCHAR(100) NULL,
	country_code VARCHAR(10) NULL,
	city VARCHAR(150) NULL,
	industry VARCHAR(150) NULL,
	language VARCHAR(10) NULL,
	description TEXT NULL,
	source VARCHAR(100) NULL, -- AI | MANUAL | WEB | LINKEDIN | OTHER
	source_url TEXT NULL,
	ai_researched BOOLEAN DEFAULT FALSE,
	research_status VARCHAR(30) DEFAULT 'PENDING', -- PENDING | RESEARCHING | COMPLETED | INSUFFICIENT_EVIDENCE | FAILED
	research_summary TEXT NULL,
	research_inventory_context TEXT NULL,
	research_sources TEXT NULL,
	verified_name VARCHAR(255) NULL,
	business_activity TEXT NULL,
	research_evidence JSONB NULL, -- {claims, unknowns, evidence}
	research_model VARCHAR(255) NULL,
	identity_source VARCHAR(20) NULL, -- MANUAL | VERIFIED | INFERRED
	manually_verified_fields JSONB NOT NULL DEFAULT '[]'::jsonb,
	research_claim_token VARCHAR(64) NULL,
	contact_discovery_claim_token VARCHAR(64) NULL,
	researched_at TIMESTAMP NULL,
	qualification_status VARCHAR(20) DEFAULT 'PENDING', -- PENDING | QUALIFYING | COMPLETED | FAILED | INSUFFICIENT
	qualification_score INTEGER NULL, -- 0 - 100, mirrors business_fit_score
	qualification_level VARCHAR(20) NULL, -- LOW | MEDIUM | HIGH
	qualification_reason TEXT NULL,
	qualified_at TIMESTAMP NULL,
	-- Deterministic evidence-based qualification
	-- (migration 006; all nullable, NULL = not recorded,
	-- e.g. historical AI-scored rows)
	qualification_model_version VARCHAR(64) NULL,
	business_fit_score INTEGER NULL
		CHECK (
			business_fit_score IS NULL
			OR business_fit_score BETWEEN 0 AND 100
		),
	evidence_confidence_score INTEGER NULL
		CHECK (
			evidence_confidence_score IS NULL
			OR evidence_confidence_score BETWEEN 0 AND 100
		),
	contact_readiness_score INTEGER NULL
		CHECK (
			contact_readiness_score IS NULL
			OR contact_readiness_score BETWEEN 0 AND 100
		),
	qualification_breakdown JSONB NULL
		CHECK (
			qualification_breakdown IS NULL
			OR jsonb_typeof(qualification_breakdown) = 'object'
		),
	qualification_snapshot JSONB NULL
		CHECK (
			qualification_snapshot IS NULL
			OR jsonb_typeof(qualification_snapshot) = 'object'
		),
	contact_search_status VARCHAR(20) DEFAULT 'PENDING', -- PENDING | SEARCHING | COMPLETED | NOT_FOUND | FAILED | SKIPPED
	contact_searched_at TIMESTAMP NULL,
	created_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	CONSTRAINT chk_sales_companies_identity_source
		CHECK (
			identity_source IS NULL
			OR identity_source IN (
				'MANUAL', 'VERIFIED', 'INFERRED'
			)
		),
	CONSTRAINT chk_sales_companies_manually_verified_fields
		CHECK (
			jsonb_typeof(
				manually_verified_fields
			) = 'array'
		)
);


-- Contacts found inside potential client companies
CREATE TABLE IF NOT EXISTS sales_contacts (
	sales_contact_id SERIAL PRIMARY KEY,
	sales_company_id INTEGER NOT NULL,
	first_name VARCHAR(150) NULL,
	last_name VARCHAR(150) NULL,
	job_title VARCHAR(255) NULL,
	email VARCHAR(255) NULL,
	phone VARCHAR(100) NULL,
	linkedin_url TEXT NULL,
	source_url TEXT NULL,
	source_type VARCHAR(30) NULL,
	language VARCHAR(10) NULL,
	is_primary BOOLEAN DEFAULT FALSE,
	do_not_contact BOOLEAN DEFAULT FALSE,
	-- Phase 2 verified contact discovery (migration 005;
	-- all nullable, NULL = not recorded)
	contact_type VARCHAR(30) NULL,
	department VARCHAR(150) NULL,
	whatsapp VARCHAR(100) NULL,
	contact_form_url TEXT NULL,
	verification_status VARCHAR(30) NULL
		CHECK (
			verification_status IS NULL
			OR verification_status IN (
				'VERIFIED', 'UNVERIFIED', 'INFERRED',
                'OFFICIAL_PUBLISHED',
                'EXTERNALLY_CORROBORATED',
                'UNVERIFIED_SUGGESTION',
				'MANUAL', 'REJECTED'
			)
		),
	confidence_score INTEGER NULL
		CHECK (
			confidence_score IS NULL
			OR confidence_score BETWEEN 0 AND 100
		),
	relevance_score INTEGER NULL
		CHECK (
			relevance_score IS NULL
			OR relevance_score BETWEEN 0 AND 100
		),
	evidence TEXT NULL,
	discovered_at TIMESTAMP NULL,
	channel_provenance JSONB NULL
		CHECK (
			channel_provenance IS NULL
			OR jsonb_typeof(channel_provenance) = 'object'
		),
	created_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	CONSTRAINT fk_sales_contact_company
		FOREIGN KEY (sales_company_id) REFERENCES sales_companies(sales_company_id)
		ON DELETE CASCADE
);


-- Potential clients and sales pipeline
CREATE TABLE IF NOT EXISTS sales_leads (
	sales_lead_id SERIAL PRIMARY KEY,
	sales_company_id INTEGER NOT NULL,
	primary_contact_id INTEGER NULL,
	market VARCHAR(20) NULL, -- LATAM | SWEDEN | OTHER
	country VARCHAR(100) NULL,
	language VARCHAR(10) NULL,
	stage VARCHAR(30) DEFAULT 'NEW', -- NEW | RESEARCHING | CONTACTED | REPLIED | INTERESTED | DEMO | NEGOTIATION | WON | LOST
	score INTEGER DEFAULT 0, -- 0 - 100
	score_reason TEXT NULL,
	source VARCHAR(100) NULL,
	next_action VARCHAR(255) NULL,
	next_action_at TIMESTAMP NULL,
	last_contact_at TIMESTAMP NULL,
	notes TEXT NULL,
	ai_summary TEXT NULL,
	created_by INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	CONSTRAINT fk_sales_lead_company
		FOREIGN KEY (sales_company_id) REFERENCES sales_companies(sales_company_id)
		ON DELETE CASCADE,
	CONSTRAINT fk_sales_lead_contact
		FOREIGN KEY (primary_contact_id) REFERENCES sales_contacts(sales_contact_id)
		ON DELETE SET NULL
);


-- Conversations with potential clients
CREATE TABLE IF NOT EXISTS sales_conversations (
	conversation_id SERIAL PRIMARY KEY,
	sales_lead_id INTEGER NOT NULL,
	sales_contact_id INTEGER NULL,
	channel VARCHAR(30) DEFAULT 'EMAIL', -- EMAIL | LINKEDIN | WHATSAPP | PHONE | OTHER
	subject VARCHAR(500) NULL,
	external_thread_id VARCHAR(500) NULL,
	status VARCHAR(30) DEFAULT 'OPEN', -- OPEN | WAITING_REPLY | CLOSED
	started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	last_message_at TIMESTAMP NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	CONSTRAINT fk_sales_conversation_lead
		FOREIGN KEY (sales_lead_id) REFERENCES sales_leads(sales_lead_id)
		ON DELETE CASCADE,
	CONSTRAINT fk_sales_conversation_contact
		FOREIGN KEY (sales_contact_id) REFERENCES sales_contacts(sales_contact_id)
		ON DELETE SET NULL
);


-- Messages sent and received
CREATE TABLE IF NOT EXISTS sales_messages (
	sales_message_id SERIAL PRIMARY KEY,
	conversation_id INTEGER NOT NULL,
	direction VARCHAR(20) NOT NULL, -- INBOUND | OUTBOUND
	sender_type VARCHAR(20) NOT NULL, -- AI | USER | CONTACT | SYSTEM
	subject VARCHAR(500) NULL,
	message TEXT NOT NULL,
	provider_message_id VARCHAR(500) NULL,
	in_reply_to_provider_message_id VARCHAR(500) NULL,
	email_references TEXT NULL,
	send_claimed_at TIMESTAMP NULL,
	send_claim_token VARCHAR(64) NULL,
	send_error TEXT NULL,
	send_resolved_by_user_id INTEGER NULL
		REFERENCES users(user_id) ON DELETE SET NULL,
	send_resolved_at TIMESTAMP NULL,
	send_resolution_evidence TEXT NULL,
	send_attempt_history TEXT NULL,
	post_send_pending BOOLEAN NOT NULL DEFAULT FALSE,
	send_attempt_started_at TIMESTAMP NULL,
	smtp_accepted_at TIMESTAMP NULL,
	source_inbound_message_id INTEGER NULL
		REFERENCES sales_messages(sales_message_id)
		ON DELETE SET NULL,
	-- Phase 4 outreach metadata (migration 007)
	outreach_kind VARCHAR(30) NULL
		CHECK (outreach_kind IS NULL
			OR outreach_kind IN ('INITIAL', 'FOLLOW_UP')),
	-- Phase 5C-1 follow-up metadata (migration 011)
	follow_up_step INTEGER NULL
		CHECK (follow_up_step IS NULL OR follow_up_step >= 1),
	follow_up_anchor_message_id INTEGER NULL
		REFERENCES sales_messages(sales_message_id)
		ON DELETE SET NULL,
	follow_up_recipient_email VARCHAR(320) NULL,
	follow_up_terminal_reason VARCHAR(100) NULL,
	follow_up_terminal_at TIMESTAMPTZ NULL,
	CONSTRAINT sales_messages_follow_up_terminal_shape
		CHECK (
			follow_up_terminal_reason IS NULL
			OR status = 'DISCARDED'
		),
	outreach_snapshot JSONB NULL
		CHECK (outreach_snapshot IS NULL
			OR jsonb_typeof(outreach_snapshot) = 'object'),
	outreach_claim_refs JSONB NULL
		CHECK (outreach_claim_refs IS NULL
			OR jsonb_typeof(outreach_claim_refs) = 'array'),
	outreach_language VARCHAR(10) NULL,
	outreach_recipient_contact_id INTEGER NULL
		REFERENCES sales_contacts(sales_contact_id)
		ON DELETE SET NULL,
	outreach_product_knowledge_version VARCHAR(64) NULL,
	outreach_snapshot_hash VARCHAR(64) NULL,
	outreach_company_id INTEGER NULL
		REFERENCES sales_companies(sales_company_id)
		ON DELETE SET NULL,
	outreach_channel VARCHAR(20) NULL
		CHECK (outreach_channel IS NULL
			OR outreach_channel IN ('EMAIL')),
	outreach_assertions JSONB NULL
		CHECK (outreach_assertions IS NULL
			OR jsonb_typeof(outreach_assertions) = 'array'),
	outreach_approved_hash VARCHAR(64) NULL,
	-- Phase 5B reply generation metadata (migration 010)
	reply_generation_method VARCHAR(20) NULL
		CHECK (
			reply_generation_method IS NULL
			OR reply_generation_method IN ('AI', 'MANUAL', 'TEMPLATE')
		),
	reply_template_key VARCHAR(60) NULL,
	reply_language VARCHAR(10) NULL
		CHECK (
			reply_language IS NULL
			OR reply_language IN ('es', 'en', 'sv')
		),
	reply_recipient_contact_id INTEGER NULL
		REFERENCES sales_contacts(sales_contact_id)
		ON DELETE SET NULL,
	reply_recipient_email VARCHAR(320) NULL,
	status VARCHAR(30) DEFAULT 'DRAFT', -- DRAFT | PENDING_APPROVAL | APPROVED | SENDING | SEND_UNCERTAIN | SENT | DELIVERED | RECEIVED | FAILED
	ai_generated BOOLEAN DEFAULT FALSE,
	ai_model VARCHAR(100) NULL,
	approved BOOLEAN DEFAULT FALSE,
	approved_by_user_id INTEGER NULL,
	approved_at TIMESTAMP NULL,
	sent_at TIMESTAMP NULL,
	received_at TIMESTAMP NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	CONSTRAINT fk_sales_message_conversation
		FOREIGN KEY (conversation_id) REFERENCES sales_conversations(conversation_id)
		ON DELETE CASCADE,
	CONSTRAINT fk_sales_message_approved_user
		FOREIGN KEY (approved_by_user_id) REFERENCES users(user_id)
		ON DELETE SET NULL
);


CREATE UNIQUE INDEX IF NOT EXISTS
	idx_sales_messages_provider_message_unique
ON sales_messages (
	trim(both '<>' from provider_message_id)
)
WHERE provider_message_id IS NOT NULL;


-- AI SALES: Automatic AI draft generation jobs
CREATE TABLE IF NOT EXISTS sales_ai_draft_jobs (
    source_inbound_message_id INTEGER PRIMARY KEY
        REFERENCES sales_messages(sales_message_id)
        ON DELETE CASCADE,

    status VARCHAR(20) NOT NULL DEFAULT 'PENDING'
        CHECK (
            status IN (
                'PENDING', 'PROCESSING',
                'COMPLETED', 'FAILED'
            )
        ),

    attempts INTEGER NOT NULL DEFAULT 0
        CHECK (attempts >= 0),

    next_attempt_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    claimed_at TIMESTAMP NULL,

    claim_token VARCHAR(64) NULL,

    last_error TEXT NULL,

    created_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_sales_ai_draft_jobs_pending
ON sales_ai_draft_jobs (next_attempt_at)
WHERE status = 'PENDING';

CREATE INDEX IF NOT EXISTS idx_sales_ai_draft_jobs_processing
ON sales_ai_draft_jobs (claimed_at)
WHERE status = 'PROCESSING';


-- Complete activity history for every lead
CREATE TABLE IF NOT EXISTS sales_activities (
	activity_id SERIAL PRIMARY KEY,
	sales_lead_id INTEGER NOT NULL,
	activity_type VARCHAR(100) NOT NULL, -- lead_created | research | message_generated | email_sent | reply_received | stage_changed | etc.
	description TEXT NULL,
	metadata JSONB NULL,
	created_by_type VARCHAR(20) DEFAULT 'SYSTEM', -- USER | AI | SYSTEM
	created_by_user_id INTEGER NULL,
	created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
	CONSTRAINT fk_sales_activity_lead
		FOREIGN KEY (sales_lead_id) REFERENCES sales_leads(sales_lead_id)
		ON DELETE CASCADE,
	CONSTRAINT fk_sales_activity_user
		FOREIGN KEY (created_by_user_id) REFERENCES users(user_id)
		ON DELETE SET NULL
);


-- AI SALES MODULE INDEXES

-- Prevent duplicate AI Sales email messages
CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_messages_provider_message_id_unique
ON sales_messages (provider_message_id)
WHERE provider_message_id IS NOT NULL;

-- One active (non-discarded) reply draft per inbound
-- message; discarded drafts stay as history and a new
-- manual/template/AI draft may then be created (010).
CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_messages_source_inbound_active_unique
ON sales_messages (source_inbound_message_id)
WHERE source_inbound_message_id IS NOT NULL
  AND status <> 'DISCARDED';



-- AI SALES MODULE: Message read status per administrator
CREATE TABLE IF NOT EXISTS sales_message_reads (
    sales_message_id INTEGER NOT NULL
        REFERENCES sales_messages(sales_message_id)
        ON DELETE CASCADE,

    user_id INTEGER NOT NULL
        REFERENCES users(user_id)
        ON DELETE CASCADE,

    read_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (sales_message_id, user_id)
);

CREATE INDEX IF NOT EXISTS idx_sales_message_reads_user
    ON sales_message_reads(user_id);



-- CREATE INDEX IF NOT EXISTS idx_sales_companies_market
-- ON sales_companies(market);

-- CREATE INDEX IF NOT EXISTS idx_sales_companies_country
-- ON sales_companies(country);

-- CREATE INDEX IF NOT EXISTS idx_sales_companies_domain
-- ON sales_companies(domain);

-- CREATE INDEX IF NOT EXISTS idx_sales_contacts_company
-- ON sales_contacts(sales_company_id);

-- CREATE INDEX IF NOT EXISTS idx_sales_contacts_email
-- ON sales_contacts(email);

-- CREATE INDEX IF NOT EXISTS idx_sales_leads_company
-- ON sales_leads(sales_company_id);

-- CREATE INDEX IF NOT EXISTS idx_sales_leads_market
-- ON sales_leads(market);

-- CREATE INDEX IF NOT EXISTS idx_sales_leads_stage
-- ON sales_leads(stage);

-- CREATE INDEX IF NOT EXISTS idx_sales_leads_score
-- ON sales_leads(score);

-- CREATE INDEX IF NOT EXISTS idx_sales_leads_next_action
-- ON sales_leads(next_action_at);

-- CREATE INDEX IF NOT EXISTS idx_sales_conversations_lead
-- ON sales_conversations(sales_lead_id);

-- CREATE INDEX IF NOT EXISTS idx_sales_messages_conversation
-- ON sales_messages(conversation_id);

-- CREATE INDEX IF NOT EXISTS idx_sales_messages_status
-- ON sales_messages(status);

-- CREATE INDEX IF NOT EXISTS idx_sales_activities_lead
-- ON sales_activities(sales_lead_id);

-- AI SALES: Asynchronous prospect discovery jobs

CREATE TABLE IF NOT EXISTS sales_discovery_jobs (
    sales_discovery_job_id SERIAL PRIMARY KEY,

    user_id INTEGER NOT NULL
        REFERENCES users(user_id)
        ON DELETE CASCADE,

    request_key VARCHAR(64) NOT NULL,

    request_payload JSONB NOT NULL,

    result_payload JSONB NULL,

    status VARCHAR(20) NOT NULL DEFAULT 'PENDING'
        CHECK (
            status IN (
                'PENDING', 'PROCESSING',
                'COMPLETED', 'FAILED'
            )
        ),

    attempts INTEGER NOT NULL DEFAULT 0
        CHECK (attempts >= 0),

    next_attempt_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    claimed_at TIMESTAMP NULL,

    claim_token VARCHAR(64) NULL,

    last_error TEXT NULL,

    created_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    completed_at TIMESTAMP NULL,

    UNIQUE (user_id, request_key)
);

CREATE INDEX IF NOT EXISTS idx_sales_discovery_jobs_pending
ON sales_discovery_jobs (
    next_attempt_at,
    sales_discovery_job_id
)
WHERE status = 'PENDING';

CREATE INDEX IF NOT EXISTS idx_sales_discovery_jobs_processing
ON sales_discovery_jobs (claimed_at)
WHERE status = 'PROCESSING';

CREATE INDEX IF NOT EXISTS idx_sales_discovery_jobs_user
ON sales_discovery_jobs (user_id, created_at DESC);

-- AI SALES: Asynchronous research-only re-run/retry jobs
-- (migration 004; keep convergent with
-- 004_ai_sales_research_jobs.sql)

CREATE TABLE IF NOT EXISTS sales_research_jobs (
    sales_research_job_id SERIAL PRIMARY KEY,

    user_id INTEGER NOT NULL
        REFERENCES users(user_id)
        ON DELETE CASCADE,

    sales_company_id INTEGER NOT NULL
        REFERENCES sales_companies(sales_company_id)
        ON DELETE CASCADE,

    request_key VARCHAR(64) NOT NULL,

    request_payload JSONB NOT NULL,

    result_payload JSONB NULL,

    diagnostics JSONB NULL
        CHECK (
            diagnostics IS NULL
            OR jsonb_typeof(diagnostics) = 'object'
        ),

    status VARCHAR(20) NOT NULL DEFAULT 'PENDING'
        CHECK (
            status IN (
                'PENDING', 'PROCESSING',
                'COMPLETED', 'FAILED'
            )
        ),

    outcome VARCHAR(30) NULL
        CHECK (
            outcome IS NULL
            OR outcome IN (
                'COMPLETED', 'INSUFFICIENT_EVIDENCE'
            )
        ),

    previous_research_status VARCHAR(30) NULL,

    attempts INTEGER NOT NULL DEFAULT 0
        CHECK (attempts >= 0),

    next_attempt_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    claimed_at TIMESTAMP NULL,

    claim_token VARCHAR(64) NULL,

    last_error TEXT NULL,

    created_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    completed_at TIMESTAMP NULL,

    UNIQUE (user_id, request_key),

    CHECK (
        (status = 'COMPLETED') = (outcome IS NOT NULL)
    ),

    CHECK (
        (status = 'PROCESSING') = (claim_token IS NOT NULL)
    )
);

CREATE UNIQUE INDEX IF NOT EXISTS
    uq_sales_research_jobs_active_company
ON sales_research_jobs (sales_company_id)
WHERE status IN ('PENDING', 'PROCESSING');

CREATE INDEX IF NOT EXISTS idx_sales_research_jobs_pending
ON sales_research_jobs (
    next_attempt_at,
    sales_research_job_id
)
WHERE status = 'PENDING';

CREATE INDEX IF NOT EXISTS idx_sales_research_jobs_processing
ON sales_research_jobs (claimed_at)
WHERE status = 'PROCESSING';

CREATE INDEX IF NOT EXISTS idx_sales_research_jobs_user_company
ON sales_research_jobs (
    user_id,
    sales_company_id,
    created_at DESC
);

-- AI SALES: Asynchronous verified contact discovery jobs
-- (migration 005; keep convergent with
-- 005_ai_sales_contact_discovery.sql). The sales_contacts
-- Phase 2 columns and sales_companies.
-- contact_discovery_claim_token are declared inline above.

CREATE TABLE IF NOT EXISTS sales_contact_discovery_jobs (
    sales_contact_discovery_job_id SERIAL PRIMARY KEY,

    user_id INTEGER NOT NULL
        REFERENCES users(user_id)
        ON DELETE CASCADE,

    sales_company_id INTEGER NOT NULL
        REFERENCES sales_companies(sales_company_id)
        ON DELETE CASCADE,

    request_key VARCHAR(64) NOT NULL,

    request_payload JSONB NOT NULL,

    result_payload JSONB NULL,

    diagnostics JSONB NULL
        CHECK (
            diagnostics IS NULL
            OR jsonb_typeof(diagnostics) = 'object'
        ),

    status VARCHAR(20) NOT NULL DEFAULT 'PENDING'
        CHECK (
            status IN (
                'PENDING', 'PROCESSING',
                'COMPLETED', 'FAILED'
            )
        ),

    outcome VARCHAR(30) NULL
        CHECK (
            outcome IS NULL
            OR outcome IN (
                'COMPLETED', 'NO_CONTACTS_FOUND',
                'INSUFFICIENT_EVIDENCE'
            )
        ),

    previous_contact_search_status VARCHAR(30) NULL,

    attempts INTEGER NOT NULL DEFAULT 0
        CHECK (attempts >= 0),

    next_attempt_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    claimed_at TIMESTAMP NULL,

    claim_token VARCHAR(64) NULL,

    last_error TEXT NULL,

    created_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    completed_at TIMESTAMP NULL,

    UNIQUE (user_id, request_key),

    CHECK (
        (status = 'COMPLETED') = (outcome IS NOT NULL)
    ),

    CHECK (
        (status = 'PROCESSING') = (claim_token IS NOT NULL)
    )
);

CREATE UNIQUE INDEX IF NOT EXISTS
    uq_sales_contact_discovery_jobs_active_company
ON sales_contact_discovery_jobs (sales_company_id)
WHERE status IN ('PENDING', 'PROCESSING');

CREATE INDEX IF NOT EXISTS
    idx_sales_contact_discovery_jobs_pending
ON sales_contact_discovery_jobs (
    next_attempt_at,
    sales_contact_discovery_job_id
)
WHERE status = 'PENDING';

CREATE INDEX IF NOT EXISTS
    idx_sales_contact_discovery_jobs_processing
ON sales_contact_discovery_jobs (claimed_at)
WHERE status = 'PROCESSING';

CREATE INDEX IF NOT EXISTS
    idx_sales_contact_discovery_jobs_user_company
ON sales_contact_discovery_jobs (
    user_id,
    sales_company_id,
    created_at DESC
);

CREATE INDEX IF NOT EXISTS
    idx_sales_contacts_company_email_lower
ON sales_contacts (sales_company_id, lower(email))
WHERE email IS NOT NULL;

CREATE INDEX IF NOT EXISTS
    idx_sales_contacts_company_phone
ON sales_contacts (sales_company_id, phone)
WHERE phone IS NOT NULL;

-- AI SALES: Deterministic evidence-based qualification
-- history (migration 006; keep convergent with
-- 006_ai_sales_evidence_qualification.sql). The
-- sales_companies qualification dimension/breakdown/
-- snapshot columns are declared inline above. One row per
-- qualification attempt, including INSUFFICIENT_EVIDENCE
-- attempts that preserve the historical score; never
-- dropped on rollback (audit trail).

CREATE TABLE IF NOT EXISTS sales_qualification_history (
    sales_qualification_history_id SERIAL PRIMARY KEY,

    sales_company_id INTEGER NOT NULL
        REFERENCES sales_companies(sales_company_id)
        ON DELETE CASCADE,

    qualified_by INTEGER NULL
        REFERENCES users(user_id)
        ON DELETE SET NULL,

    model_version VARCHAR(64) NOT NULL,

    outcome VARCHAR(30) NOT NULL,

    business_fit INTEGER NULL
        CHECK (
            business_fit IS NULL
            OR business_fit BETWEEN 0 AND 100
        ),

    evidence_confidence INTEGER NULL
        CHECK (
            evidence_confidence IS NULL
            OR evidence_confidence BETWEEN 0 AND 100
        ),

    contact_readiness INTEGER NULL
        CHECK (
            contact_readiness IS NULL
            OR contact_readiness BETWEEN 0 AND 100
        ),

    level VARCHAR(20) NULL
        CHECK (
            level IS NULL
            OR level IN ('LOW', 'MEDIUM', 'HIGH')
        ),

    reason_code VARCHAR(64) NULL,

    reason TEXT NULL,

    breakdown JSONB NULL
        CHECK (
            breakdown IS NULL
            OR jsonb_typeof(breakdown) = 'object'
        ),

    snapshot JSONB NULL
        CHECK (
            snapshot IS NULL
            OR jsonb_typeof(snapshot) = 'object'
        ),

    qualified_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    created_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS
    idx_sales_qualification_history_company
ON sales_qualification_history (
    sales_company_id,
    qualified_at DESC,
    sales_qualification_history_id DESC
);

-- AI SALES: Personalized outreach (migration 007;
-- keep convergent). Columns declared inline above.

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_messages_initial_outreach_unique
ON sales_messages (conversation_id)
WHERE outreach_kind = 'INITIAL'
  AND status <> 'DISCARDED';

CREATE TABLE IF NOT EXISTS sales_contact_suppressions (
    sales_contact_suppression_id SERIAL PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    reason VARCHAR(100) NOT NULL DEFAULT 'OPT_OUT',
    source VARCHAR(100) NULL,
    sales_company_id INTEGER NULL
        REFERENCES sales_companies(sales_company_id)
        ON DELETE SET NULL,
    sales_contact_id INTEGER NULL
        REFERENCES sales_contacts(sales_contact_id)
        ON DELETE SET NULL,
    created_by INTEGER NULL
        REFERENCES users(user_id) ON DELETE SET NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_contact_suppressions_email_lower
ON sales_contact_suppressions (lower(email));

CREATE TABLE IF NOT EXISTS sales_outreach_jobs (
    sales_outreach_job_id SERIAL PRIMARY KEY,
    -- Nullable since migration 011: system-scheduled
    -- follow-ups have no operator; manual scheduling
    -- records the operator here.
    user_id INTEGER NULL
        REFERENCES users(user_id) ON DELETE CASCADE,
    sales_company_id INTEGER NOT NULL
        REFERENCES sales_companies(sales_company_id)
        ON DELETE CASCADE,
    conversation_id INTEGER NOT NULL
        REFERENCES sales_conversations(conversation_id)
        ON DELETE CASCADE,
    sales_contact_id INTEGER NOT NULL
        REFERENCES sales_contacts(sales_contact_id)
        ON DELETE CASCADE,
    kind VARCHAR(20) NOT NULL DEFAULT 'INITIAL'
        CHECK (kind IN ('INITIAL', 'REGENERATE', 'FOLLOW_UP')),
    -- Phase 5C-1 follow-up scheduling (migration 011)
    sequence_step INTEGER NULL
        CHECK (sequence_step IS NULL OR sequence_step >= 1),
    anchor_message_id INTEGER NULL
        REFERENCES sales_messages(sales_message_id)
        ON DELETE SET NULL,
    recipient_email VARCHAR(320) NULL,
    due_at TIMESTAMPTZ NULL,
    cancelled_at TIMESTAMPTZ NULL,
    cancellation_reason VARCHAR(100) NULL,
    channel VARCHAR(20) NOT NULL DEFAULT 'EMAIL'
        CHECK (channel IN ('EMAIL')),
    target_message_id INTEGER NULL
        REFERENCES sales_messages(sales_message_id)
        ON DELETE CASCADE,
    expected_updated_at TIMESTAMP NULL,
    request_key VARCHAR(128) NOT NULL,
    request_payload JSONB NOT NULL DEFAULT '{}'::jsonb
        CHECK (jsonb_typeof(request_payload) = 'object'),
    status VARCHAR(20) NOT NULL DEFAULT 'PENDING'
        CHECK (status IN (
            'SCHEDULED', 'PENDING', 'PROCESSING',
            'COMPLETED', 'CANCELLED', 'FAILED'
        )),
    attempts INTEGER NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    next_attempt_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    claimed_at TIMESTAMPTZ NULL,
    claim_token VARCHAR(64) NULL,
    sales_message_id INTEGER NULL
        REFERENCES sales_messages(sales_message_id)
        ON DELETE SET NULL,
    last_error TEXT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (user_id, request_key),
    CONSTRAINT sales_outreach_jobs_follow_up_shape
        CHECK (
            kind <> 'FOLLOW_UP'
            OR (
                sequence_step IS NOT NULL
                AND anchor_message_id IS NOT NULL
                AND recipient_email IS NOT NULL
                AND due_at IS NOT NULL
            )
        ),
    CONSTRAINT sales_outreach_jobs_cancelled_reason
        CHECK (
            status <> 'CANCELLED'
            OR cancellation_reason IS NOT NULL
        )
);

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_outreach_jobs_active_conversation
ON sales_outreach_jobs (conversation_id)
WHERE status IN ('PENDING', 'PROCESSING');

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_outreach_jobs_active_scope
ON sales_outreach_jobs (
    sales_company_id, sales_contact_id, channel
)
WHERE status IN ('PENDING', 'PROCESSING');

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_messages_initial_outreach_scope_unique
ON sales_messages (
    outreach_company_id,
    outreach_recipient_contact_id,
    outreach_channel
)
WHERE outreach_kind = 'INITIAL'
  AND status <> 'DISCARDED'
  AND outreach_company_id IS NOT NULL
  AND outreach_recipient_contact_id IS NOT NULL
  AND outreach_channel IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_sales_outreach_jobs_pending
ON sales_outreach_jobs (next_attempt_at)
WHERE status = 'PENDING';

-- AI SALES: Reliable inbound synchronization
-- (migration 008; keep convergent).

CREATE TABLE IF NOT EXISTS sales_mailbox_sync_state (
    mailbox_key VARCHAR(255) NOT NULL,
    folder VARCHAR(255) NOT NULL DEFAULT 'INBOX',
    uidvalidity BIGINT NULL
        CHECK (uidvalidity IS NULL OR uidvalidity > 0),
    last_uid BIGINT NOT NULL DEFAULT 0
        CHECK (last_uid >= 0),
    bootstrap_uidnext BIGINT NULL
        CHECK (bootstrap_uidnext IS NULL
            OR bootstrap_uidnext > 0),
    historical_last_uid BIGINT NOT NULL DEFAULT 0
        CHECK (historical_last_uid >= 0),
    bootstrap_completed_at TIMESTAMPTZ NULL,
    last_sync_at TIMESTAMPTZ NULL,
    last_error VARCHAR(100) NULL,
    created_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (mailbox_key, folder)
);

CREATE TABLE IF NOT EXISTS sales_inbound_events (
    sales_inbound_event_id SERIAL PRIMARY KEY,
    mailbox_key VARCHAR(255) NOT NULL,
    folder VARCHAR(255) NOT NULL DEFAULT 'INBOX',
    uidvalidity BIGINT NOT NULL CHECK (uidvalidity > 0),
    uid BIGINT NOT NULL CHECK (uid > 0),
    provider_message_id_normalized VARCHAR(500) NULL,
    from_email VARCHAR(255) NULL,
    to_email VARCHAR(255) NULL,
    subject VARCHAR(500) NULL,
    email_date_at TIMESTAMPTZ NULL,
    body_text TEXT NULL
        CHECK (body_text IS NULL
            OR char_length(body_text) <= 100000),
    headers JSONB NOT NULL DEFAULT '{}'::jsonb
        CHECK (jsonb_typeof(headers) = 'object'),
    processing_status VARCHAR(20) NOT NULL DEFAULT 'PENDING'
        CHECK (processing_status IN (
            'PENDING', 'PROCESSED', 'QUARANTINED',
            'HISTORICAL', 'DUPLICATE', 'FAILED'
        )),
    match_status VARCHAR(20) NOT NULL
        DEFAULT 'NOT_EVALUATED'
        CHECK (match_status IN (
            'NOT_EVALUATED', 'MATCHED', 'UNMATCHED',
            'AMBIGUOUS', 'DUPLICATE'
        )),
    status_reason VARCHAR(100) NULL,
    conversation_id INTEGER NULL
        REFERENCES sales_conversations(conversation_id)
        ON DELETE SET NULL,
    sales_contact_id INTEGER NULL
        REFERENCES sales_contacts(sales_contact_id)
        ON DELETE SET NULL,
    sales_message_id INTEGER NULL
        REFERENCES sales_messages(sales_message_id)
        ON DELETE SET NULL,
    attempts INTEGER NOT NULL DEFAULT 0
        CHECK (attempts >= 0),
    next_attempt_at TIMESTAMPTZ NULL,
    last_error VARCHAR(100) NULL,
    processed_at TIMESTAMPTZ NULL,
    -- Phase 5A-2 (migration 009; keep convergent).
    classification VARCHAR(30) NULL
        CHECK (classification IS NULL OR classification IN (
            'COMMERCIAL_REPLY', 'OPT_OUT',
            'OUT_OF_OFFICE', 'AUTO_REPLY',
            'HARD_BOUNCE', 'SOFT_BOUNCE',
            'AMBIGUOUS', 'UNCLASSIFIED'
        )),
    classification_reason VARCHAR(100) NULL,
    classification_policy_version VARCHAR(50) NULL,
    classification_signals JSONB NOT NULL
        DEFAULT '[]'::jsonb
        CHECK (jsonb_typeof(classification_signals)
            = 'array'),
    review_status VARCHAR(20) NOT NULL
        DEFAULT 'NOT_REQUIRED'
        CHECK (review_status IN (
            'NOT_REQUIRED', 'PENDING_REVIEW', 'RESOLVED'
        )),
    reviewed_by INTEGER NULL
        REFERENCES users(user_id) ON DELETE SET NULL,
    reviewed_at TIMESTAMPTZ NULL,
    review_action VARCHAR(50) NULL,
    classification_override_by INTEGER NULL
        REFERENCES users(user_id) ON DELETE SET NULL,
    classification_override_at TIMESTAMPTZ NULL,
    classification_override_reason VARCHAR(255) NULL,
    affected_recipient VARCHAR(255) NULL
        CHECK (affected_recipient IS NULL
            OR affected_recipient
                = lower(affected_recipient)),
    blocking_email VARCHAR(255) NULL
        CHECK (blocking_email IS NULL
            OR blocking_email = lower(blocking_email)),
    created_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (mailbox_key, folder, uidvalidity, uid)
);

CREATE TABLE IF NOT EXISTS sales_communication_holds (
    sales_communication_hold_id SERIAL PRIMARY KEY,
    email VARCHAR(255) NOT NULL,
    reason VARCHAR(100) NOT NULL
        CHECK (reason IN (
            'OPT_OUT_PENDING_REVIEW',
            'BOUNCE_PENDING_REVIEW',
            'AMBIGUOUS_PENDING_REVIEW'
        )),
    status VARCHAR(30) NOT NULL DEFAULT 'ACTIVE'
        CHECK (status IN (
            'ACTIVE', 'RELEASED', 'CONVERTED_SUPPRESSION'
        )),
    source_inbound_event_id INTEGER NULL
        REFERENCES sales_inbound_events(
            sales_inbound_event_id)
        ON DELETE SET NULL,
    sales_company_id INTEGER NULL
        REFERENCES sales_companies(sales_company_id)
        ON DELETE SET NULL,
    sales_contact_id INTEGER NULL
        REFERENCES sales_contacts(sales_contact_id)
        ON DELETE SET NULL,
    created_by INTEGER NULL
        REFERENCES users(user_id) ON DELETE SET NULL,
    released_by INTEGER NULL
        REFERENCES users(user_id) ON DELETE SET NULL,
    released_at TIMESTAMPTZ NULL,
    release_reason VARCHAR(255) NULL,
    created_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP
);

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_communication_holds_active_email
ON sales_communication_holds (lower(email))
WHERE status = 'ACTIVE';

CREATE TABLE IF NOT EXISTS
    sales_communication_hold_events (
    sales_communication_hold_event_id SERIAL PRIMARY KEY,
    sales_communication_hold_id INTEGER NOT NULL
        REFERENCES sales_communication_holds(
            sales_communication_hold_id)
        ON DELETE CASCADE,
    sales_inbound_event_id INTEGER NOT NULL
        REFERENCES sales_inbound_events(
            sales_inbound_event_id)
        ON DELETE CASCADE,
    email VARCHAR(255) NOT NULL
        CHECK (email = lower(email)),
    reason VARCHAR(100) NOT NULL
        CHECK (reason IN (
            'OPT_OUT_PENDING_REVIEW',
            'BOUNCE_PENDING_REVIEW',
            'AMBIGUOUS_PENDING_REVIEW'
        )),
    status VARCHAR(20) NOT NULL DEFAULT 'ACTIVE'
        CHECK (status IN ('ACTIVE', 'RESOLVED')),
    resolved_by INTEGER NULL
        REFERENCES users(user_id) ON DELETE SET NULL,
    resolved_at TIMESTAMPTZ NULL,
    resolution_action VARCHAR(50) NULL,
    created_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL
        DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (sales_communication_hold_id,
            sales_inbound_event_id)
);

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_hold_events_active_event
ON sales_communication_hold_events
    (sales_inbound_event_id)
WHERE status = 'ACTIVE';

CREATE INDEX IF NOT EXISTS
    idx_sales_hold_events_hold_status
ON sales_communication_hold_events
    (sales_communication_hold_id, status);

CREATE INDEX IF NOT EXISTS
    idx_sales_hold_events_email_status
ON sales_communication_hold_events
    (lower(email), status);

CREATE INDEX IF NOT EXISTS
    idx_sales_inbound_events_provider_message
ON sales_inbound_events (provider_message_id_normalized)
WHERE provider_message_id_normalized IS NOT NULL;

CREATE INDEX IF NOT EXISTS
    idx_sales_inbound_events_retry
ON sales_inbound_events (next_attempt_at)
WHERE processing_status IN ('PENDING', 'FAILED');

CREATE INDEX IF NOT EXISTS
    idx_sales_inbound_events_status
ON sales_inbound_events (processing_status, match_status);

CREATE INDEX IF NOT EXISTS
    idx_sales_inbound_events_conversation
ON sales_inbound_events (conversation_id)
WHERE conversation_id IS NOT NULL;

CREATE INDEX IF NOT EXISTS
    idx_sales_inbound_events_review
ON sales_inbound_events (review_status, created_at)
WHERE review_status = 'PENDING_REVIEW';

CREATE INDEX IF NOT EXISTS
    idx_sales_inbound_events_classification
ON sales_inbound_events (classification)
WHERE classification IS NOT NULL;


-- AI SALES: Deterministic commercial follow-up
-- scheduling (migration 011; keep convergent).

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_messages_follow_up_step_unique
ON sales_messages (conversation_id, follow_up_step)
WHERE outreach_kind = 'FOLLOW_UP'
  AND status <> 'DISCARDED';

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_messages_follow_up_anchor_unique
ON sales_messages (
    follow_up_anchor_message_id, follow_up_step
)
WHERE outreach_kind = 'FOLLOW_UP'
  AND status <> 'DISCARDED'
  AND follow_up_anchor_message_id IS NOT NULL;

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_outreach_jobs_follow_up_step_unique
ON sales_outreach_jobs (conversation_id, sequence_step)
WHERE kind = 'FOLLOW_UP'
  AND status IN (
      'SCHEDULED', 'PENDING', 'PROCESSING', 'COMPLETED'
  );

CREATE UNIQUE INDEX IF NOT EXISTS
    idx_sales_outreach_jobs_follow_up_request_unique
ON sales_outreach_jobs (request_key)
WHERE kind = 'FOLLOW_UP'
  AND status IN (
      'SCHEDULED', 'PENDING', 'PROCESSING', 'COMPLETED'
  );

CREATE INDEX IF NOT EXISTS
    idx_sales_outreach_jobs_follow_up_due
ON sales_outreach_jobs (due_at)
WHERE kind = 'FOLLOW_UP' AND status = 'SCHEDULED';

CREATE INDEX IF NOT EXISTS
    idx_sales_outreach_jobs_follow_up_conversation
ON sales_outreach_jobs (conversation_id, sequence_step)
WHERE kind = 'FOLLOW_UP';
