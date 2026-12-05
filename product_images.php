<?php
/**
 * Super administrator product image management
 */
require_once __DIR__ . '/config/functions.php';
requireRole(ROLE_SUPER_ADMIN);
ensureProductImagesSchema();

$title = 'Product Images';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_image') {
    $returnPage = max(1, (int)($_POST['page'] ?? 1));
    if (!verify_csrf()) {
        setFlash('error', 'Invalid security token. Refresh the page and try again.');
        header("Location: " . BASE_URL . "/product_images.php?page=" . $returnPage);
        exit;
    }

    $categoryId = (int)($_POST['category_id'] ?? 0);
    $productId = (int)($_POST['product_id'] ?? 0);
    $product = db()->fetchOne(
        "SELECT id FROM products WHERE id = :id AND category_id = :category_id",
        [':id' => $productId, ':category_id' => $categoryId]
    );
    if (!$product) {
        setFlash('error', 'Select a valid category and a product from that category.');
        header("Location: " . BASE_URL . "/product_images.php");
        exit;
    }

    $file = $_FILES['product_image'] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        setFlash('error', 'Choose a product image to upload.');
        header("Location: " . BASE_URL . "/product_images.php");
        exit;
    }
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        setFlash('error', 'The image upload failed. Check that the image is within the server upload limit.');
        header("Location: " . BASE_URL . "/product_images.php");
        exit;
    }
    if ((int)$file['size'] <= 0 || (int)$file['size'] > 5 * 1024 * 1024) {
        setFlash('error', 'Product images must be 5 MB or smaller.');
        header("Location: " . BASE_URL . "/product_images.php");
        exit;
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        setFlash('error', 'The uploaded file could not be verified.');
        header("Location: " . BASE_URL . "/product_images.php");
        exit;
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!isset($extensions[$mime]) || getimagesize($file['tmp_name']) === false) {
        setFlash('error', 'Only valid JPG, PNG, or WEBP images are allowed.');
        header("Location: " . BASE_URL . "/product_images.php");
        exit;
    }

    if (!is_dir(UPLOAD_DIR) && !mkdir(UPLOAD_DIR, 0755, true) && !is_dir(UPLOAD_DIR)) {
        setFlash('error', 'The product image upload folder could not be created.');
        header("Location: " . BASE_URL . "/product_images.php");
        exit;
    }

    $imageName = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    $imagePath = UPLOAD_DIR . DIRECTORY_SEPARATOR . $imageName;
    $existingImage = db()->fetchOne(
        "SELECT image_path FROM product_images WHERE product_id = :product_id",
        [':product_id' => $productId]
    );
    if (!move_uploaded_file($file['tmp_name'], $imagePath)) {
        setFlash('error', 'The product image could not be uploaded.');
        header("Location: " . BASE_URL . "/product_images.php");
        exit;
    }

    try {
        db()->query(
            "INSERT INTO product_images (product_id, image_path) VALUES (:product_id, :image_path)
             ON DUPLICATE KEY UPDATE image_path = VALUES(image_path)",
            [':product_id' => $productId, ':image_path' => $imageName]
        );
    } catch (PDOException $e) {
        if (is_file($imagePath) && !unlink($imagePath)) {
            error_log('Could not remove a product image after its database update failed: ' . $imageName);
        }
        throw $e;
    }

    $oldImageName = basename((string)($existingImage['image_path'] ?? ''));
    if (
        preg_match('/\A[a-f0-9]{32}\.(jpg|png|webp)\z/', $oldImageName)
        && $oldImageName !== $imageName
        && is_file(UPLOAD_DIR . DIRECTORY_SEPARATOR . $oldImageName)
        && !unlink(UPLOAD_DIR . DIRECTORY_SEPARATOR . $oldImageName)
    ) {
        setFlash('error', 'Image updated, but the previous image file could not be removed.');
    } else {
        setFlash('success', 'Product image uploaded successfully.');
    }
    header("Location: " . BASE_URL . "/product_images.php?page=" . $returnPage);
    exit;
}

$categories = db()->fetchAll("SELECT id, name FROM categories ORDER BY sort_order ASC, name ASC");
$allProducts = db()->fetchAll(
    "SELECT id, category_id, name, code
     FROM products
     ORDER BY name ASC"
);
$totalProducts = (int)(db()->fetchOne("SELECT COUNT(*) AS total FROM products")['total'] ?? 0);
$perPage = 10;
$totalPages = max(1, (int)ceil($totalProducts / $perPage));
$imagePage = min(max(1, (int)($_GET['page'] ?? 1)), $totalPages);
$offset = ($imagePage - 1) * $perPage;
$products = db()->fetchAll(
    "SELECT p.id, p.category_id, p.name, p.code, c.name AS category_name, pi.image_path, pi.created_at
     FROM products p
     LEFT JOIN categories c ON c.id = p.category_id
     LEFT JOIN product_images pi ON pi.product_id = p.id
     ORDER BY c.sort_order ASC, p.name ASC
     LIMIT $perPage OFFSET $offset"
);

require_once __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/sidebar.php';
?>

<main class="flex-1 overflow-y-auto p-4 sm:p-6 lg:p-8 bg-[#0c0c0e]">
    <div class="max-w-6xl mx-auto space-y-6">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="text-2xl font-black tracking-tight text-white">Product Images</h2>
                <p class="text-xs text-stone-400">View product image records and upload or replace one image per product.</p>
            </div>
            <button type="button" onclick="openProductImageUpload()" class="inline-flex items-center justify-center gap-2 rounded-2xl bg-red-600 px-4 py-2.5 text-xs font-bold text-white shadow-lg shadow-red-900/40 transition hover:bg-red-500">
                <i class="fa-solid fa-upload"></i> Upload Image
            </button>
        </div>

        <?php if (!$products): ?>
            <div class="rounded-3xl border border-stone-800 bg-stone-900 p-8 text-center text-sm text-stone-500">No products found.</div>
        <?php else: ?>
        <div class="overflow-hidden rounded-3xl border border-stone-800 bg-stone-900 shadow-xl">
            <div class="overflow-x-auto">
                <table class="w-full min-w-[900px] text-left text-xs">
                    <thead class="border-b border-stone-800 bg-stone-950 text-[10px] font-bold uppercase tracking-wider text-stone-400">
                        <tr>
                            <th class="p-4">Product</th>
                            <th class="p-4">Product Code</th>
                            <th class="p-4">Category</th>
                            <th class="p-4">Created At</th>
                            <th class="p-4">Image Status</th>
                            <th class="p-4 text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-stone-800">
                        <?php foreach ($products as $product): ?>
                        <tr class="hover:bg-stone-950/60">
                            <td class="p-4 font-bold text-white"><?= e($product['name']) ?></td>
                            <td class="p-4 font-mono text-stone-400"><?= e($product['code']) ?></td>
                            <td class="p-4 text-stone-300"><?= e($product['category_name'] ?? 'Uncategorized') ?></td>
                            <td class="p-4 text-stone-300"><?= !empty($product['created_at']) ? e(formatDate($product['created_at'], 'M d, Y h:i A')) : '-' ?></td>
                            <td class="p-4">
                                <?php if (!empty($product['image_path'])): ?>
                                    <span class="rounded-full border border-emerald-800 bg-emerald-950 px-2.5 py-1 text-[10px] font-bold text-emerald-300">Uploaded</span>
                                <?php else: ?>
                                    <span class="rounded-full border border-stone-700 bg-stone-800 px-2.5 py-1 text-[10px] font-bold text-stone-400">Not uploaded</span>
                                <?php endif; ?>
                            </td>
                            <td class="p-4">
                                <div class="flex items-center justify-center gap-2">
                                    <button
                                        type="button"
                                        onclick="viewProductImage(this)"
                                        data-image-src="<?= !empty($product['image_path']) ? e(BASE_URL . '/assets/uploads/' . rawurlencode(basename($product['image_path']))) : '' ?>"
                                        data-product-name="<?= e($product['name']) ?>"
                                        <?= empty($product['image_path']) ? 'disabled' : '' ?>
                                        class="rounded-lg p-2 <?= !empty($product['image_path']) ? 'text-sky-400 hover:bg-sky-950/50' : 'cursor-not-allowed text-stone-600' ?>"
                                        title="<?= !empty($product['image_path']) ? 'View image' : 'No image uploaded' ?>"
                                        aria-label="View image for <?= e($product['name']) ?>">
                                        <i class="fa-solid fa-eye"></i>
                                    </button>
                                    <button
                                        type="button"
                                        onclick="editProductImage(this)"
                                        data-category-id="<?= (int)$product['category_id'] ?>"
                                        data-product-id="<?= (int)$product['id'] ?>"
                                        class="rounded-lg p-2 text-amber-400 hover:bg-amber-950/50"
                                        title="Edit image"
                                        aria-label="Edit image for <?= e($product['name']) ?>">
                                        <i class="fa-solid fa-pen-to-square"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <div class="flex flex-col gap-3 text-xs sm:flex-row sm:items-center sm:justify-between">
            <p class="text-stone-400">Showing <?= $totalProducts > 0 ? $offset + 1 : 0 ?>–<?= min($offset + $perPage, $totalProducts) ?> of <?= $totalProducts ?> products</p>
            <?php if ($totalPages > 1): ?>
            <div class="flex items-center gap-2">
                <?php if ($imagePage > 1): ?>
                    <a href="<?= BASE_URL ?>/product_images.php?page=<?= $imagePage - 1 ?>" class="rounded-lg border border-stone-700 bg-stone-900 px-3 py-2 font-bold text-stone-300 hover:bg-stone-800">Previous</a>
                <?php else: ?>
                    <span class="rounded-lg border border-stone-800 px-3 py-2 text-stone-600">Previous</span>
                <?php endif; ?>
                <span class="px-2 font-semibold text-stone-400">Page <?= $imagePage ?> of <?= $totalPages ?></span>
                <?php if ($imagePage < $totalPages): ?>
                    <a href="<?= BASE_URL ?>/product_images.php?page=<?= $imagePage + 1 ?>" class="rounded-lg border border-stone-700 bg-stone-900 px-3 py-2 font-bold text-stone-300 hover:bg-stone-800">Next</a>
                <?php else: ?>
                    <span class="rounded-lg border border-stone-800 px-3 py-2 text-stone-600">Next</span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</main>

<div id="product-image-upload-modal" class="modal-overlay fixed inset-0 z-50 hidden items-center justify-center bg-black/80 p-4 backdrop-blur-xs">
    <div class="w-full max-w-lg rounded-3xl border border-stone-200 bg-white p-6 shadow-2xl">
        <div class="mb-5 flex items-center justify-between border-b border-stone-100 pb-3">
            <div>
                <h3 id="product-image-modal-title" class="text-base font-extrabold text-stone-900">Upload Product Image</h3>
                <p id="product-image-modal-description" class="mt-1 text-xs text-stone-500">Choose a category, product, then image.</p>
            </div>
            <button type="button" onclick="closeModal('product-image-upload-modal')" class="rounded-lg p-2 text-stone-400 hover:bg-stone-100 hover:text-stone-700" aria-label="Close upload form">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>

        <form method="POST" action="<?= BASE_URL ?>/product_images.php" enctype="multipart/form-data" class="space-y-4">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="upload_image">
            <input type="hidden" name="page" value="<?= $imagePage ?>">
            <div>
                <label for="product-image-category" class="mb-1 block text-xs font-bold text-stone-700">Category *</label>
                <select id="product-image-category" name="category_id" required onchange="filterProductImageOptions()" class="w-full rounded-xl border border-stone-200 bg-stone-50 px-3.5 py-2.5 text-xs text-stone-900">
                    <option value="">Select a category</option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?= (int)$category['id'] ?>"><?= e($category['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="product-image-product" class="mb-1 block text-xs font-bold text-stone-700">Product *</label>
                <select id="product-image-product" name="product_id" required disabled class="w-full rounded-xl border border-stone-200 bg-stone-50 px-3.5 py-2.5 text-xs text-stone-900 disabled:cursor-not-allowed disabled:opacity-60">
                    <option value="">Select a category first</option>
                    <?php foreach ($allProducts as $product): ?>
                        <option value="<?= (int)$product['id'] ?>" data-category-id="<?= (int)$product['category_id'] ?>"><?= e($product['name']) ?> (<?= e($product['code']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="product-image-file" class="mb-1 block text-xs font-bold text-stone-700">Image * <span class="font-normal text-stone-500">(JPG, PNG, or WEBP; max 5 MB)</span></label>
                <input id="product-image-file" type="file" name="product_image" accept="image/jpeg,image/png,image/webp" required class="w-full rounded-xl border border-stone-200 bg-stone-50 px-3 py-2 text-xs text-stone-700">
            </div>
            <div class="flex gap-2 border-t border-stone-100 pt-4">
                <button type="button" onclick="closeModal('product-image-upload-modal')" class="flex-1 rounded-xl bg-stone-100 py-2.5 text-xs font-bold text-stone-700 hover:bg-stone-200">Cancel</button>
                <button id="product-image-submit-button" type="submit" class="flex-1 rounded-xl bg-red-600 py-2.5 text-xs font-bold text-white hover:bg-red-500">Submit Image</button>
            </div>
        </form>
    </div>
</div>

<div id="product-image-view-modal" class="modal-overlay fixed inset-0 z-50 hidden items-center justify-center bg-black/80 p-4 backdrop-blur-xs">
    <div class="w-full max-w-3xl rounded-3xl border border-stone-700 bg-stone-950 p-5 shadow-2xl">
        <div class="mb-4 flex items-center justify-between border-b border-stone-800 pb-3">
            <h3 id="product-image-view-title" class="text-base font-extrabold text-white">Product Image</h3>
            <button type="button" onclick="closeModal('product-image-view-modal')" class="rounded-lg p-2 text-stone-400 hover:bg-stone-800 hover:text-white" aria-label="Close image preview">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
        <div class="flex max-h-[75vh] items-center justify-center overflow-auto rounded-2xl bg-black p-2">
            <img id="product-image-preview" src="" alt="" class="max-h-[70vh] max-w-full rounded-xl object-contain">
        </div>
    </div>
</div>

<script>
function filterProductImageOptions() {
    const categoryId = document.getElementById('product-image-category').value;
    const productSelect = document.getElementById('product-image-product');
    let selectedProductIsVisible = false;

    Array.from(productSelect.options).forEach((option, index) => {
        if (index === 0) return;
        const matchesCategory = categoryId !== '' && option.dataset.categoryId === categoryId;
        option.hidden = !matchesCategory;
        option.disabled = !matchesCategory;
        if (matchesCategory && option.selected) selectedProductIsVisible = true;
    });

    productSelect.disabled = categoryId === '';
    if (!selectedProductIsVisible) productSelect.value = '';
    productSelect.options[0].textContent = categoryId ? 'Select a product' : 'Select a category first';
}

function openProductImageUpload() {
    const form = document.querySelector('#product-image-upload-modal form');
    form.reset();
    document.getElementById('product-image-modal-title').textContent = 'Upload Product Image';
    document.getElementById('product-image-modal-description').textContent = 'Choose a category, product, then image.';
    document.getElementById('product-image-submit-button').textContent = 'Submit Image';
    filterProductImageOptions();
    openModal('product-image-upload-modal');
}

function editProductImage(button) {
    openProductImageUpload();
    const categorySelect = document.getElementById('product-image-category');
    categorySelect.value = button.dataset.categoryId;
    filterProductImageOptions();
    document.getElementById('product-image-product').value = button.dataset.productId;
    document.getElementById('product-image-modal-title').textContent = 'Edit Product Image';
    document.getElementById('product-image-modal-description').textContent = 'Choose a replacement image for this product.';
    document.getElementById('product-image-submit-button').textContent = 'Update Image';
}

function viewProductImage(button) {
    document.getElementById('product-image-preview').src = button.dataset.imageSrc;
    document.getElementById('product-image-preview').alt = button.dataset.productName;
    document.getElementById('product-image-view-title').textContent = button.dataset.productName;
    openModal('product-image-view-modal');
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
