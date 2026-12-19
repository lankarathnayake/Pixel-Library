-- Profiles keep name, photo, notes and custom fields. Full name, date of birth, rating and talent lists are gone.
DROP TABLE talent_list_actor;
DROP TABLE talent_list;
ALTER TABLE actor_profile DROP COLUMN full_name, DROP COLUMN dob, DROP COLUMN rating;
