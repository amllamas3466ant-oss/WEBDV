<?php
/*
 * ADMIN DASHBOARD - admin only.
 * This single require blocks every visitor who is not logged in through
 * admin_login.php, before any HTML or data is produced.
 */
require_once __DIR__ . '/require_admin.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/products.php';

$pageTitle = 'Azulis | Admin Dashboard';

/* ---------- 1. Bags the owner has hidden ---------- */
$hiddenIds = [];

$hiddenResult = $conn->query('SELECT product_id FROM hidden_products');

if ($hiddenResult) {
    while ($row = $hiddenResult->fetch_row()) {
        $hiddenIds[(int) $row[0]] = true;
    }
}

/* ---------- 2. Order statuses + a shared "go back" redirect ---------- */
$orderStatuses = ['Pending', 'Shipped', 'Delivered', 'Cancelled'];

/**
 * Send the owner back to the dashboard, keeping the category filter
 * and jumping to the section they were working in.
 */
function redirect_back(string $hash = ''): void
{
    $cat = trim((string) ($_POST['return_cat'] ?? ''));
    $url = 'admin_dashboard.php' . ($cat !== '' ? '?cat=' . urlencode($cat) : '');

    if ($hash !== '') {
        $url .= '#' . $hash;
    }

    header('Location: ' . $url);
    exit;
}

/* ---------- 3. Hide or show one bag (no stock / back in stock) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_product') {
    $productId = (int) ($_POST['product_id'] ?? 0);

    if (isset($products[$productId])) {
        if (isset($hiddenIds[$productId])) {
            $stmt = $conn->prepare('DELETE FROM hidden_products WHERE product_id = ?');
            $message = 'is back in stock and visible in the shop again.';
        } else {
            $stmt = $conn->prepare('INSERT IGNORE INTO hidden_products (product_id) VALUES (?)');
            $message = 'is now out of stock and hidden from the shop.';
        }

        $stmt->bind_param('i', $productId);
        $stmt->execute();
        $stmt->close();

        set_flash('success', $products[$productId]['name'] . ' ' . $message);
    }

    // Redirect back so refreshing the page cannot repeat the action.
    redirect_back('admin-items');
}

/* ---------- 3b. Save edits to an existing bag ---------- */
$productCategories = [
    'handbags'  => 'Handbags',
    'crossbody' => 'Crossbody',
    'totes'     => 'Totes',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_product') {
    $productId = (int) ($_POST['product_id'] ?? 0);

    $name        = trim((string) ($_POST['name'] ?? ''));
    $category    = trim((string) ($_POST['category'] ?? ''));
    $tag         = trim((string) ($_POST['tag'] ?? ''));
    $priceInput  = str_replace([',', ' '], '', (string) ($_POST['price'] ?? ''));
    $image       = trim((string) ($_POST['image'] ?? ''));
    $dimensions  = trim((string) ($_POST['dimensions'] ?? ''));
    $material    = trim((string) ($_POST['material'] ?? ''));
    $description = trim((string) ($_POST['description'] ?? ''));

    $errors = [];

    if ($name === '') {
        $errors[] = 'The item name is required.';
    }

    if (!isset($productCategories[$category])) {
        $errors[] = 'Choose a valid category.';
    }

    if ($priceInput === '' || !is_numeric($priceInput) || (float) $priceInput <= 0) {
        $errors[] = 'Enter a price greater than 0.';
    }

    if ($image === '') {
        $errors[] = 'The photo file name is required.';
    }

    if (!isset($products[$productId])) {
        $errors[] = 'That item could not be found.';
    }

    if ($errors) {
        set_flash('error', implode(' ', $errors));
        redirect_back('admin-items');
    }

    $price = round((float) $priceInput, 2);

    $stmt = $conn->prepare(
        'UPDATE products
         SET name = ?, category = ?, tag = ?, price = ?, image = ?, dimensions = ?, material = ?, description = ?
         WHERE id = ?'
    );
    $stmt->bind_param('sssdssssi', $name, $category, $tag, $price, $image, $dimensions, $material, $description, $productId);
    $stmt->execute();
    $stmt->close();

    set_flash('success', $name . ' was updated.');

    redirect_back('admin-items');
}

/* ---------- 4. Change an order's status ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
    $orderId   = (int) ($_POST['order_id'] ?? 0);
    $newStatus = trim((string) ($_POST['status'] ?? ''));

    // Only the four allowed statuses can ever reach the database.
    if ($orderId > 0 && in_array($newStatus, $orderStatuses, true)) {
        // Make sure the order really exists before saying it was updated.
        $check = $conn->prepare('SELECT id FROM orders WHERE id = ? LIMIT 1');
        $check->bind_param('i', $orderId);
        $check->execute();
        $orderExists = $check->get_result()->num_rows === 1;
        $check->close();

        if ($orderExists) {
            $stmt = $conn->prepare('UPDATE orders SET status = ? WHERE id = ?');
            $stmt->bind_param('si', $newStatus, $orderId);
            $stmt->execute();
            $stmt->close();

            set_flash('success', 'Order #' . $orderId . ' is now ' . $newStatus . '.');
        } else {
            set_flash('error', 'Order #' . $orderId . ' was not found.');
        }
    } else {
        set_flash('error', 'That order status could not be updated.');
    }

    redirect_back('orders');
}

/* ---------- 5. Visible items first, hidden items moved below ---------- */
$visibleItems = [];
$hiddenItems  = [];

foreach ($products as $productId => $product) {
    if (isset($hiddenIds[$productId])) {
        $hiddenItems[] = $product;
    } else {
        $visibleItems[] = $product;
    }
}

$allItems = array_merge($visibleItems, $hiddenItems);

/* ---------- 6. Category filter for the item cards ---------- */
$categories = [
    'all'       => 'All Bags',
    'handbags'  => 'Handbags',
    'crossbody' => 'Crossbody',
    'totes'     => 'Totes',
];

$activeCategory = $_GET['cat'] ?? 'all';

if (!isset($categories[$activeCategory])) {
    $activeCategory = 'all';
}

$filteredItems = $activeCategory === 'all'
    ? $visibleItems
    : array_values(array_filter(
        $visibleItems,
        static fn($item) => $item['category'] === $activeCategory
    ));

/* ---------- 7. Small summary numbers ---------- */
$customerCount = (int) $conn->query('SELECT COUNT(*) FROM users')->fetch_row()[0];
$orderCount    = (int) $conn->query('SELECT COUNT(*) FROM orders')->fetch_row()[0];

$revenueRow = $conn->query('SELECT COALESCE(SUM(total), 0) FROM orders')->fetch_row();
$revenue    = (float) $revenueRow[0];

$pendingCount = (int) $conn->query("SELECT COUNT(*) FROM orders WHERE status = 'Pending'")->fetch_row()[0];

/* ---------- 8. Latest orders with the customer who placed them ---------- */
$orders = $conn->query(
    'SELECT o.id, o.customer_name, o.total, o.status, o.created_at, u.email
     FROM orders o
     JOIN users u ON u.id = o.user_id
     ORDER BY o.created_at DESC
     LIMIT 10'
)->fetch_all(MYSQLI_ASSOC);

/* The bags inside each of those orders, grouped by order id. */
$orderItems = [];

if ($orders) {
    $itemsStmt = $conn->prepare(
        'SELECT product_id, product_name, price, quantity
         FROM order_items
         WHERE order_id = ?
         ORDER BY id'
    );

    foreach ($orders as $order) {
        $orderedId = (int) $order['id'];

        $itemsStmt->bind_param('i', $orderedId);
        $itemsStmt->execute();
        $orderItems[$orderedId] = $itemsStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }

    $itemsStmt->close();
}

/* ---------- 9. Registered customers ---------- */
$customers = $conn->query(
    'SELECT id, full_name, email, username, created_at
     FROM users
     ORDER BY created_at DESC
     LIMIT 10'
)->fetch_all(MYSQLI_ASSOC);

$flash = get_flash();

$money = static fn($amount) => '₱' . number_format((float) $amount, 2);
$adminName = $_SESSION['admin_name'] ?? 'Admin';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
    <link rel="stylesheet" href="shop.css">
    <link rel="stylesheet" href="styles.css?v=20261213">
</head>
<body>

    <header>
        <a href="Index.php" class="logo"><img src="Logo.png" alt="Azulis Logo"></a>
        <nav>
            <a href="admin_dashboard.php" class="active">Dashboard</a>
            <a href="admin_account.php">Account</a>
            <a href="admin_logout.php">Log Out</a>
        </nav>
        <div class="icons">
            <span class="user-greeting"><?= htmlspecialchars($adminName, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
    </header>

    <main class="admin-main">

        <!-- GREETING -->
        <div class="admin-heading">
            <p class="eyebrow">Admin Area</p>
            <h1>Welcome, <?= htmlspecialchars($adminName, ENT_QUOTES, 'UTF-8') ?>!</h1>
            <p>Here is everything that is happening with Azulis right now.</p>
        </div>

        <?php if ($flash): ?>
            <div class="toast-notif <?= htmlspecialchars($flash['type'], ENT_QUOTES, 'UTF-8') ?>" role="status" aria-live="polite">
                <?= htmlspecialchars($flash['message'], ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <!-- SUMMARY CARDS -->
        <section class="admin-stats">
            <article class="stat-card">
                <p class="stat-label">Customers</p>
                <p class="stat-value"><?= $customerCount ?></p>
            </article>

            <article class="stat-card">
                <p class="stat-label">Orders</p>
                <p class="stat-value"><?= $orderCount ?></p>
            </article>

            <article class="stat-card">
                <p class="stat-label">Pending</p>
                <p class="stat-value"><?= $pendingCount ?></p>
            </article>

            <article class="stat-card">
                <p class="stat-label">Total Sales</p>
                <p class="stat-value"><?= $money($revenue) ?></p>
            </article>
        </section>

        <!-- ALL ITEMS: one separate card per bag, filtered by category -->
        <section class="admin-items" id="admin-items">

            <div class="admin-items-head">
                <p class="eyebrow">Inventory</p>
                <h2>All Items (<?= count($allItems) ?>)</h2>
                <p class="admin-panel-note">
                    Switch a bag <strong>off</strong> when it has no stock &mdash; it leaves the shop and moves to the
                    <strong>Out of Stock</strong> table below. Use <strong>Edit details</strong> to change a price, photo or description.
                    <strong><?= count($hiddenItems) ?></strong>
                    <?= count($hiddenItems) === 1 ? 'bag is' : 'bags are' ?> currently turned off.
                </p>
            </div>
            <div class="filter-tabs admin-filter-tabs">
                <?php foreach ($categories as $key => $label): ?>
                    <a class="filter-btn <?= $activeCategory === $key ? 'active' : '' ?>"
                       href="admin_dashboard.php?cat=<?= urlencode($key) ?>#admin-items"><?= $label ?></a>
                <?php endforeach; ?>
            </div>

            <?php if (!$filteredItems): ?>
                <p class="admin-empty">No items in this category yet.</p>
            <?php else: ?>
                <div class="product-grid admin-item-grid">
                    <?php foreach ($filteredItems as $item): ?>
                        <article class="product-card">
                            <div class="product-image-wrap">
                                <?php if ($item['tag'] !== ''): ?>
                                    <span class="product-badge"><?= htmlspecialchars($item['tag'], ENT_QUOTES, 'UTF-8') ?></span>
                                <?php endif; ?>

                                <img src="<?= htmlspecialchars($item['image'], ENT_QUOTES, 'UTF-8') ?>"
                                     alt="<?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>">
                            </div>

                            <div class="product-info">
                                <span class="product-cat"><?= ucfirst(htmlspecialchars($item['category'], ENT_QUOTES, 'UTF-8')) ?></span>
                                <h2 class="product-title"><?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?></h2>
                                <p class="product-price"><?= $money($item['price']) ?></p>

                                <form method="post" action="admin_dashboard.php" class="admin-item-form">
                                    <input type="hidden" name="action" value="toggle_product">
                                    <input type="hidden" name="product_id" value="<?= (int) $item['id'] ?>">
                                    <input type="hidden" name="return_cat" value="<?= htmlspecialchars($activeCategory, ENT_QUOTES, 'UTF-8') ?>">
                                    <button type="submit"
                                            class="stock-switch is-on"
                                            role="switch"
                                            aria-checked="true"
                                            aria-label="Turn off <?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>">
                                        <span class="stock-switch-track"><span class="stock-switch-knob"></span></span>
                                        <span class="stock-switch-label">On</span>
                                    </button>
                                </form>

                                <!-- EDIT THIS BAG (admin only) -->
                                <details class="admin-item-edit">
                                    <summary>Edit details</summary>

                                    <form method="post" action="admin_dashboard.php" class="admin-form admin-item-fields">
                                        <input type="hidden" name="action" value="update_product">
                                        <input type="hidden" name="product_id" value="<?= (int) $item['id'] ?>">
                                        <input type="hidden" name="return_cat" value="<?= htmlspecialchars($activeCategory, ENT_QUOTES, 'UTF-8') ?>">
                                        <?php $formItem = $item; include __DIR__ . '/admin_item_fields.php'; ?>

                                        <div class="admin-actions">
                                            <button type="submit">Save Changes</button>
                                        </div>
                                    </form>
                                </details>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <!-- OUT OF STOCK: turned-off bags live in their own table -->
        <section class="admin-panel admin-hidden-panel" id="admin-hidden">
            <h2>Out of Stock (<?= count($hiddenItems) ?>)</h2>

            <?php if (!$hiddenItems): ?>
                <p class="admin-empty">No items are turned off &mdash; every bag is currently in the shop.</p>
            <?php else: ?>
                <p class="admin-panel-note">
                    These bags are <strong>hidden from the shop</strong> and cannot be ordered.
                    Switch one <strong>on</strong> once the stock is back.
                </p>

                <div class="admin-table-wrap">
                    <table class="admin-table admin-hidden-table">
                        <thead>
                            <tr>
                                <th>Item</th>
                                <th>Category</th>
                                <th>Price</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($hiddenItems as $item): ?>
                                <tr>
                                    <td>
                                        <div class="hidden-item-cell">
                                            <img class="hidden-thumb"
                                                 src="<?= htmlspecialchars($item['image'], ENT_QUOTES, 'UTF-8') ?>"
                                                 alt="">
                                            <span><?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </div>
                                    </td>
                                    <td><?= ucfirst(htmlspecialchars($item['category'], ENT_QUOTES, 'UTF-8')) ?></td>
                                    <td><?= $money($item['price']) ?></td>
                                    <td>
                                        <form method="post" action="admin_dashboard.php">
                                            <input type="hidden" name="action" value="toggle_product">
                                            <input type="hidden" name="product_id" value="<?= (int) $item['id'] ?>">
                                            <input type="hidden" name="return_cat" value="<?= htmlspecialchars($activeCategory, ENT_QUOTES, 'UTF-8') ?>">
                                            <button type="submit"
                                                    class="stock-switch is-off"
                                                    role="switch"
                                                    aria-checked="false"
                                                    aria-label="Turn on <?= htmlspecialchars($item['name'], ENT_QUOTES, 'UTF-8') ?>">
                                                <span class="stock-switch-track"><span class="stock-switch-knob"></span></span>
                                                <span class="stock-switch-label">Off</span>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- ORDERS TABLE -->
        <section class="admin-panel" id="orders">
            <h2>Latest Orders</h2>

            <?php if (!$orders): ?>
                <p class="admin-empty">No orders yet. Orders appear here after a logged-in customer checks out.</p>
            <?php else: ?>
                <div class="admin-table-wrap">
                    <table class="admin-table">
                        <thead>
                            <tr>
                                <th>Order</th>
                                <th>Customer</th>
                                <th>Email</th>
                                <th>Total</th>
                                <th>Status</th>
                                <th>Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($orders as $order): ?>
                                <tr>
                                    <td>#<?= (int) $order['id'] ?></td>
                                    <td><?= htmlspecialchars($order['customer_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($order['email'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= $money($order['total']) ?></td>
                                    <td>
                                        <form method="post" action="admin_dashboard.php" class="order-status-form">
                                            <input type="hidden" name="action" value="update_status">
                                            <input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
                                            <input type="hidden" name="return_cat" value="<?= htmlspecialchars($activeCategory, ENT_QUOTES, 'UTF-8') ?>">
                                            <select name="status" aria-label="Status of order #<?= (int) $order['id'] ?>">
                                                <?php foreach ($orderStatuses as $statusOption): ?>
                                                    <option value="<?= $statusOption ?>" <?= $order['status'] === $statusOption ? 'selected' : '' ?>><?= $statusOption ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="admin-mini-btn">Save</button>
                                        </form>
                                    </td>
                                    <td><?= date('M j, Y g:i A', strtotime($order['created_at'])) ?></td>
                                </tr>

                                <?php $items = $orderItems[(int) $order['id']] ?? []; ?>
                                <tr class="order-items-row">
                                    <td colspan="6">
                                        <details class="order-details">
                                            <summary>
                                                <i class="fa-solid fa-chevron-down"></i>
                                                <?= count($items) ?> <?= count($items) === 1 ? 'bag' : 'bags' ?> in order #<?= (int) $order['id'] ?>
                                            </summary>

                                            <?php if (!$items): ?>
                                                <p class="admin-empty">No items were saved for this order.</p>
                                            <?php else: ?>
                                                <table class="order-items-mini">
                                                    <thead>
                                                        <tr>
                                                            <th>Bag</th>
                                                            <th>Price</th>
                                                            <th>Qty</th>
                                                            <th>Subtotal</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php foreach ($items as $item): ?>
                                                            <?php $itemProduct = $products[(int) $item['product_id']] ?? null; ?>
                                                            <tr>
                                                                <td>
                                                                    <div class="order-item-name">
                                                                        <?php if ($itemProduct): ?>
                                                                            <img class="hidden-thumb"
                                                                                 src="<?= htmlspecialchars($itemProduct['image'], ENT_QUOTES, 'UTF-8') ?>"
                                                                                 alt="">
                                                                        <?php endif; ?>
                                                                        <span><?= htmlspecialchars($item['product_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                                                    </div>
                                                                </td>
                                                                <td><?= $money($item['price']) ?></td>
                                                                <td>&times;<?= (int) $item['quantity'] ?></td>
                                                                <td><?= $money($item['price'] * $item['quantity']) ?></td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            <?php endif; ?>
                                        </details>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <!-- CUSTOMERS TABLE -->
        <section class="admin-panel">
            <h2>Registered Customers</h2>

            <?php if (!$customers): ?>
                <p class="admin-empty">No customer accounts yet.</p>
            <?php else: ?>
                <div class="admin-table-wrap">
                    <table class="admin-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Name</th>
                                <th>Email</th>
                                <th>Username</th>
                                <th>Joined</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($customers as $customer): ?>
                                <tr>
                                    <td><?= (int) $customer['id'] ?></td>
                                    <td><?= htmlspecialchars($customer['full_name'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($customer['email'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($customer['username'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= date('M j, Y', strtotime($customer['created_at'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

    </main>

    <?php include __DIR__ . '/footer.php'; ?>

</body>
</html>
