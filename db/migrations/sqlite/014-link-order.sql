-- The order in which bound tags and profile tags are shown on a card (chosen by the user).
ALTER TABLE term_binding ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0;
ALTER TABLE term_profile_tag ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0;
