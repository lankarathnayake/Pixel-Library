-- Custom fields belong to a category (NULL = every category, which is what existing fields keep).
ALTER TABLE field_def
	ADD COLUMN category_id INT UNSIGNED NULL,
	DROP INDEX uq_field_name,
	ADD UNIQUE KEY uq_field_name (category_id, name),
	ADD CONSTRAINT fk_fd_category FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE CASCADE;
