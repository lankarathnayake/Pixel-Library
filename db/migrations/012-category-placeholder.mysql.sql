-- Shown on the cards of a category's tags that have no photo of their own (a file name in storage/actors).
ALTER TABLE category ADD COLUMN placeholder VARCHAR(64) NULL;
