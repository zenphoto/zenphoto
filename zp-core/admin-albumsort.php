<?php
/**
 * used in sorting the images within and album
 * @package zpcore\admin
 */
// force UTF-8 Ø

define('OFFSET_PATH', 1);
require_once(dirname(__FILE__) . '/admin-globals.php');

if (isset($_REQUEST['album'])) {
	$localrights = ALBUM_RIGHTS;
} else {
	$localrights = NULL;
}
admin_securityChecks($localrights, $return = currentRelativeURL());

if (isset($_GET['album'])) {
	$folder = sanitize($_GET['album']);
	$album = AlbumBase::newAlbum($folder);
	if (!$album->isMyItem(ALBUM_RIGHTS)) {
		if (!filter::applyFilter('admin_managed_albums_access', false, $return)) {
			redirectURL(FULLWEBPATH . '/' . ZENFOLDER . '/admin.php');
		}
	}
	if (isset($_GET['saved'])) {
		XSRFdefender('save_sort');

		//	Parse the posted sort list and check the submission is complete
		//	before anything is written. checkForPostTruncation is the last
		//	field of the form, so it is missing if the submission was cut
		//	short (for example by max_input_vars); sortableListCount is
		//	posted with the list and must match the number of ids in it.
		$orderArray = array();
		$sortListValid = true;
		$sortListPosted = !empty($_POST['sortableList']) && is_string($_POST['sortableList']);
		if ($sortListPosted) {
			foreach (explode('&', $_POST['sortableList']) as $item) {
				if (!preg_match('/^id\[\]=([0-9]+)$/', $item, $matches)) {
					$sortListValid = false;
					break;
				}
				$id = (int) $matches[1];
				if ($id <= 0 || in_array($id, $orderArray, true)) {
					$sortListValid = false;
					break;
				}
				$orderArray[] = $id;
			}
		}
		$postTruncated = !isset($_POST['checkForPostTruncation']);
		if ($sortListPosted && (!isset($_POST['sortableListCount']) || !is_string($_POST['sortableListCount']) || !ctype_digit($_POST['sortableListCount']) || (int) $_POST['sortableListCount'] !== count($orderArray))) {
			$postTruncated = true;
		}
		if ($postTruncated) {
			$_GET['post_error'] = 1;
		} else {
			$newsort = '';
			$newsort_status = '';
			if (isset($_POST['albumimagesort'])) {
				list($newsort, $newsort_status) = setAdminGallerySort('albumimagesort', sanitize($_POST['albumimagesort'],3), sanitize($_POST['albumimagesort_status'],3), true);
			}

			if (isset($_POST['ids'])) { //	process bulk actions, not individual image actions.
				$action = processImageBulkActions($album);
				if (!empty($action)) {
					$_GET['bulkmessage'] = $action;
				}
			} else if ($sortListPosted && $sortListValid && $newsort == 'manual') {
				//	Check the whole list against this album before writing
				//	anything, so a list that does not match it changes nothing.
				//	The status filter can hide some images, so the posted list
				//	may be only part of the album: images that are not posted
				//	keep their current positions and the posted images take
				//	the positions they already occupy, in the posted order.
				$albumid = (int) $album->getID();
				$sql = 'SELECT `id` FROM ' . $_zp_db->prefix('images') . ' WHERE `albumid`=' . $albumid . ' ORDER BY `sort_order` ASC, `id` ASC';
				$result = $_zp_db->query($sql, false);
				$currentOrder = array();
				if ($result) {
					while ($row = $_zp_db->fetchAssoc($result)) {
						$currentOrder[] = (int) $row['id'];
					}
					$_zp_db->freeResult($result);
				}
				$posted = array_flip($orderArray);
				$valid = $result && count($currentOrder) >= count($orderArray);
				if ($valid) {
					foreach ($orderArray as $id) {
						if (!in_array($id, $currentOrder, true)) {
							$valid = false;
							break;
						}
					}
				}
				if ($valid) {
					$mergedOrder = array();
					$next = 0;
					foreach ($currentOrder as $id) {
						if (isset($posted[$id])) {
							$mergedOrder[] = $orderArray[$next];
							$next++;
						} else {
							$mergedOrder[] = $id;
						}
					}
					//	Write the new order in a single statement inside a
					//	transaction, together with the album switch to manual
					//	sorting, so a failed update leaves no partial order.
					$cases = '';
					foreach ($mergedOrder as $key => $id) {
						$cases .= ' WHEN ' . $id . ' THEN ' . $_zp_db->quote(sprintf('%03u', $key));
					}
					$sql = 'UPDATE ' . $_zp_db->prefix('images') . ' SET `sort_order`=CASE `id`' . $cases . ' ELSE `sort_order` END WHERE `albumid`=' . $albumid . ' AND `id` IN (' . implode(',', $mergedOrder) . ')';
					if ($_zp_db->query('START TRANSACTION', false)) {
						$albumTouched = false;
						$saved = $_zp_db->query($sql, false) !== false;
						if ($saved) {
							$albumTouched = true;
							$oldSortType = $album->get('sort_type');
							$oldSortDirection = $album->get('image_sortdirection');
							$oldLastChangeUser = $album->get('lastchangeuser');
							$album->setSortType("manual");
							$album->setSortDirection(false, 'image');
							$album->setLastChangeUser($_zp_current_admin_obj->getLoginName());
							if (!$album->save()) {
								//	save() also returns false when the album already
								//	had these values and no row changed, so check
								//	the stored values before giving up.
								$sql = 'SELECT `sort_type`, `image_sortdirection` FROM ' . $_zp_db->prefix('albums') . ' WHERE `id`=' . $albumid;
								$result = $_zp_db->query($sql, false);
								$row = $result ? $_zp_db->fetchAssoc($result) : false;
								if ($result) {
									$_zp_db->freeResult($result);
								}
								$saved = $row && $row['sort_type'] == 'manual' && (int) $row['image_sortdirection'] === 0;
							}
							if (!$saved) {
								$album->set('sort_type', $oldSortType);
								$album->set('image_sortdirection', $oldSortDirection);
								$album->set('lastchangeuser', $oldLastChangeUser);
							}
						}
						if ($saved && $_zp_db->query('COMMIT', false)) {
							$_GET['saved'] = 1;
						} else {
							if ($albumTouched) {
								$album->set('sort_type', $oldSortType);
								$album->set('image_sortdirection', $oldSortDirection);
								$album->set('lastchangeuser', $oldLastChangeUser);
							}
							$_zp_db->query('ROLLBACK', false);
							$_GET['edit_error'] = gettext('The sort order could not be saved.');
						}
					} else {
						$_GET['edit_error'] = gettext('The sort order could not be saved.');
					}
				}
			}
		}
	}
	if (isset($_GET['action']) && isset($_GET['image'])) {
		$action = sanitize($_GET['action']);
		$filename = sanitize($_GET['image']);
		switch ($action) {
			case 'publish': // yeah, only one but we might extend here
				XSRFdefender('imageedit');
				$album = AlbumBase::newAlbum($folder);
				$image = Image::newImage($album, $filename);
				$image->setPublished(sanitize_numeric($_GET['value']));
				if ($image->hasPublishSchedule()) {
					$image->setPublishdate(date('Y-m-d H:i:s'));
				} else if ($image->hasExpiration() || $image->hasExpired()) {
					$image->setExpiredate(null);
				}
				$image->setLastchangeUser($_zp_current_admin_obj->getLoginName());
				$image->save(); 
				break;
		}
	}
}


// Print the admin header
setAlbumSubtabs($album);
printAdminHeader('edit', 'sort');

?>

<?php
echo "\n</head>";
?>


<body>

	<?php
	$checkarray_images = array(
					gettext('*Bulk actions*')			 => 'noaction',
					gettext('Delete')							 => 'deleteall',
					gettext('Set to published')		 => 'showall',
					gettext('Set to unpublished')	 => 'hideall',
					gettext('Add tags')						 => 'addtags',
					gettext('Clear tags')					 => 'cleartags',
					gettext('Change owner')				 => 'changeowner'
	);
	if(extensionEnabled('comment_form')) { 
		$checkarray[gettext('Disable comments')] = 'commentsoff';
		$checkarray[gettext('Enable comments')] = 'commentson';
	}
	if (extensionEnabled('hitcounter')) {
		$checkarray_images[gettext('Reset hitcounter')] = 'resethitcounter';
	}
	$checkarray_images = filter::applyFilter('bulk_image_actions', $checkarray_images);

// Create our album
	if (!isset($_GET['album'])) {
		zp_error(gettext("No album provided to sort."));
	} else {
		// Layout the page
		printLogoAndLinks();
		?>

		<div id="main">
			<?php printTabs(); ?>
			<div id="content">
				<?php
				filter::applyFilter('admin_note', 'albums', 'sort');
				if ($album->getParent()) {
					$link = getAlbumBreadcrumbAdmin($album);
				} else {
					$link = '';
				}
				$alb = removeParentAlbumNames($album);
				?>
				<h1><?php printf(gettext('Edit Album: <em>%1$s%2$s</em>'), $link, $alb); ?></h1>
				<?php
				$subtab = printSubtabs();
				$parent = dirname($album->name);
				if ($parent == '/' || $parent == '.' || empty($parent)) {
					$parent = '';
				} else {
					$parent = '&amp;album=' . $parent . '&amp;tab=subalbuminfo';
				}
				?>

				<div class="tabbox">
					<?php
					if (isset($_GET['saved'])) {
						if (sanitize_numeric($_GET['saved'])) {
							consolidatedEditMessages($subtab);
						} else {
							if (isset($_GET['bulkmessage'])) {
								consolidatedEditMessages($subtab);
							} 
						}
					} 
					?>
					<form class="dirty-check" action="?page=edit&amp;album=<?php echo $album->getName(); ?>&amp;saved&amp;tab=sort" method="post" name="sortableListForm" id="sortableListForm" autocomplete="off">
						<?php 
						XSRFToken('save_sort'); 
						$oldalbumimagesort = getOption('albumimagesort');
						$oldalbumimagesort_status = getOption('albumimagesort_status');
						$direction = getOption('albumimagedirection');
						if (empty($oldalbumimagesort)) {
							$oldalbumimagesort = 'manual';
						}
						printAdminGallerySortInfo('images', $album);
						if ($oldalbumimagesort == 'manual') {
							$images = $album->getImages();	
						} else {
							$images = $album->getImages(0, 0, $oldalbumimagesort, $direction);
						}
						printAdminGallerySortSelector('albumimagesort');						
						?>
						<?php printBulkActions($checkarray_images, true); ?>
						<?php if ($oldalbumimagesort == 'manual') { ?>
							<script>
								$(function() {
									$('#images').sortable();
								});
								function postSort(form) {
									var sortableList = $('#images').sortable('serialize');
									$('#sortableList').val(sortableList);
									$('#sortableListCount').val(sortableList ? sortableList.split('&').length : 0);
									form.submit();
								}
							</script>
						<?php } ?>
						<p class="buttons">
							<a href="<?php echo WEBPATH . '/' . ZENFOLDER . '/admin-edit.php?page=edit' . $parent; ?>"><img	src="images/arrow_left_blue_round.png" alt="" /><strong><?php echo gettext("Back"); ?></strong></a>
							<button type="submit" onclick="postSort(this.form);" >
								<img	src="images/pass.png" alt="" />
								<strong><?php echo gettext("Apply"); ?></strong>
							</button>
							<a href="<?php echo WEBPATH . "/index.php?album=" . html_encode(pathurlencode($album->getName())); ?>">
								<img src="images/view.png" alt="" />
								<strong><?php echo gettext('View Album'); ?></strong>
							</a>
						</p>
						<br class="clearall" /><br />
						<p>
							<?php 
							if ($oldalbumimagesort == 'manual') {
								echo gettext("<strong>Manual sorting enabled</strong>. Set the image order by dragging them to the positions you desire."); 
							} else {
								echo gettext('Set the image order to <strong>manual</strong> above to enable drag & drop sorting.');
							}
							?>
						</p>

						<ul id="images">
							<?php
							foreach ($images as $imagename) {
								$image = Image::newImage($album, $imagename);
								if ($oldalbumimagesort_status !== 'all') {
									if($oldalbumimagesort_status == 'published' && !$image->isPublished()) {
										continue;
									} 
									if($oldalbumimagesort_status == 'unpublished' && $image->isPublished()) {
										continue;
									}
								}
								?>
								<li id="id_<?php echo $image->getID(); ?>">
									<div class="imagethumb_wrapper">
										<?php 
										$title_attr = $image->getTitle(). ' (' . html_encode($image->getName()) . ')';
										printAdminThumb($image, 'large-uncropped', 'imagethumb','', $title_attr, $image->getTitle());
										?>
									</div>
									<p>
										<?php printPublishIconLinkGallery($image, true) ?>
										<a href="<?php echo WEBPATH . "/" . ZENFOLDER; ?>/admin-edit.php?page=edit&amp;album=<?php echo pathurlencode($album->name); ?>&amp;image=<?php echo urlencode($image->filename); ?>&amp;tab=imageinfo#IT" title="<?php echo gettext('edit'); ?>"><img src="<?php echo WEBPATH . '/' . ZENFOLDER; ?>/images/pencil.png" alt=""></a>
										<?php
										if ($image->isPhoto()) {
											?>
											<a href="<?php echo html_encode(pathurlencode($image->getFullImageURL())); ?>" class="colorbox" title="zoom"><img src="<?php echo WEBPATH . '/' . ZENFOLDER; ?>/images/magnify.png" alt=""></a>
											<?php
										}
										?>
										<a href="<?php echo html_encode($image->getLink()); ?>" title="zoom" target="_blank"><img src="<?php echo WEBPATH . '/' . ZENFOLDER; ?>/images/view.png" alt=""></a>
										<?php if ($oldalbumimagesort == 'manual') { ?>	
										<input type="checkbox" name="ids[]" value="<?php echo $image->filename; ?>">	
										<?php } ?>
									</p>
								</li>
								<?php
							}
							?>
						</ul>
						<br class="clearall" />

						<div>
							<?php if ($oldalbumimagesort == 'manual') { ?>
							<input type="hidden" id="sortableList" name="sortableList" value="" />
							<input type="hidden" id="sortableListCount" name="sortableListCount" value="" />
							<?php } ?>
							<p class="buttons">
								<a href="<?php echo WEBPATH . '/' . ZENFOLDER . '/admin-edit.php?page=edit' . $parent; ?>">
									<img	src="images/arrow_left_blue_round.png" alt="" />
									<strong><?php echo gettext("Back"); ?></strong>
								</a>
								<button type="submit" onclick="postSort(this.form);" >
									<img	src="images/pass.png" alt="" />
									<strong><?php echo gettext("Apply"); ?></strong>
								</button>
								<a href="<?php echo WEBPATH . "/index.php?album=" . html_encode(pathurlencode($album->getName())); ?>">
									<img src="images/view.png" alt="" />
									<strong><?php echo gettext('View Album'); ?></strong>
								</a>
							</p>
						</div>
						<input type="hidden" name="checkForPostTruncation" value="1" />
					</form>
					<br class="clearall" />

				</div>
<?php printAlbumLegend(); ?>
			</div>

		</div>

		<?php
		printAdminFooter();
	}
	?>

</body>

<?php
echo "\n</html>";
?>
