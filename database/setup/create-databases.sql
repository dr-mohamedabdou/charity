-- Creates the four application roles and the local databases. Run once as a PostgreSQL
-- administrator; it is safe to run again. See docs/implementation/milestone-1-setup.md.
--
--   psql -v owner_password=... -v app_password=... -v auth_password=... -v scanner_password=... -f database/setup/create-databases.sql

\set ON_ERROR_STOP on

SELECT 'CREATE ROLE charity_owner' WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'charity_owner') \gexec
SELECT 'CREATE ROLE charity_app' WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'charity_app') \gexec
SELECT 'CREATE ROLE charity_auth' WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'charity_auth') \gexec
SELECT 'CREATE ROLE charity_scanner' WHERE NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'charity_scanner') \gexec

ALTER ROLE charity_owner LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD :'owner_password';
ALTER ROLE charity_app   LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD :'app_password';
ALTER ROLE charity_auth  LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD :'auth_password';
ALTER ROLE charity_scanner LOGIN NOSUPERUSER NOBYPASSRLS NOCREATEDB NOCREATEROLE PASSWORD :'scanner_password';

SELECT 'CREATE DATABASE charity OWNER charity_owner' WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'charity') \gexec
SELECT 'CREATE DATABASE charity_test OWNER charity_owner' WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = 'charity_test') \gexec

REVOKE ALL ON DATABASE charity, charity_test FROM PUBLIC;
GRANT CONNECT ON DATABASE charity, charity_test TO charity_app, charity_auth, charity_scanner;
