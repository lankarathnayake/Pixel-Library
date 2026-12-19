<?php
/**
 * GET  api/category_photo.php?id=N               the picture of a category's Home card (id 0 = the "ALL" card)
 * POST api/category_photo.php   multipart: id, photo (the image file)   -> sets it
 * POST api/category_photo.php   form: id, action=remove                 -> removes it
 * Add kind=placeholder for the picture of the category's tags that have no photo.
 */
require_once __DIR__ . '/../common/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
	try {
		$file = Profiles::imageFile(Taxonomy::categoryPhoto((int) ($_GET['id'] ?? 0), (string) ($_GET['kind'] ?? 'photo')));
	} catch (ApiException $e) {
		$file = null;
	}
	if ($file === null) {
		http_response_code(404);
		exit('No picture.');
	}
	if (isset($_GET['small'])) {
		$file = ImageThumbs::tiny($file);
	}
	FileStreamer::send($file['path'], $file['mime']);
	exit;
}

api_run(function () {
	$id = (int) ($_POST['id'] ?? 0);
	$kind = (string) ($_POST['kind'] ?? 'photo');
	if (($_POST['action'] ?? '') === 'remove') {
		Taxonomy::setCategoryPhoto($id, null, $kind);
		return ['photo' => null];
	}
	$f = $_FILES['photo'] ?? null;
	if (!$f || !is_array($f) || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
		$code = $f['error'] ?? UPLOAD_ERR_NO_FILE;
		throw new ApiException(in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The picture is too large (max 5 MB).' : 'No picture was received.');
	}
	if (!is_uploaded_file($f['tmp_name'])) {
		throw new ApiException('Invalid upload.');
	}
	return ['photo' => Taxonomy::setCategoryPhoto($id, $f['tmp_name'], $kind)];
});
