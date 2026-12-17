-- Migration to add phone column to users
ALTER TABLE users
  ADD COLUMN phone VARCHAR(32) NULL,
  ADD UNIQUE KEY uq_users_phone (phone);
