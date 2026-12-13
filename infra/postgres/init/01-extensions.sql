-- Runs once, when the database volume is first created.
CREATE EXTENSION IF NOT EXISTS postgis;
CREATE EXTENSION IF NOT EXISTS pg_trgm;

-- Separate database for the automated test suite.
CREATE DATABASE etaxmap_test OWNER etaxmap;
\connect etaxmap_test
CREATE EXTENSION IF NOT EXISTS postgis;
CREATE EXTENSION IF NOT EXISTS pg_trgm;
