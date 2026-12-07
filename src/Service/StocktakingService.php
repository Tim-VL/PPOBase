<?php declare(strict_types=1);

namespace PPOBase\Service;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;

/** Stocktaking persistence and atomic stock booking; one open draft globally. */
class StocktakingService
{
    public function __construct(
        private readonly Connection $db,
        private readonly EntityRepository $products,
        private readonly EntityRepository $bookings,
        private readonly ActivityLogService $logs,
        private readonly AdminUserResolver $users
    ) {}

    private function actor(Context $context): string
    {
        return (string) (($this->users->resolve($context)['name'] ?? 'System'));
    }

    private function inventorySql(): string
    {
        // Only active physical sellable products; skip variant parents.
        return "FROM product p
            LEFT JOIN product parent ON parent.id = p.parent_id AND parent.version_id = p.version_id
            LEFT JOIN product_translation pt ON pt.product_id = p.id AND pt.product_version_id = p.version_id
                AND pt.language_id = :language
            LEFT JOIN product_translation fallback ON fallback.product_id = p.id
                AND fallback.product_version_id = p.version_id AND fallback.language_id = :fallback
            WHERE p.version_id = :live
              AND COALESCE(p.active, parent.active, 0) = 1
              AND COALESCE(p.type, 'physical') = 'physical'
              AND COALESCE(p.child_count, 0) = 0";
    }

    private function parameters(Context $context): array
    {
        return ['language' => Uuid::fromHexToBytes($context->getLanguageId()),
            'fallback' => Uuid::fromHexToBytes(Defaults::LANGUAGE_SYSTEM),
            'live' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION)];
    }

    private function productsSql(Context $context, string $where = '', array $more = []): array
    {
        $sql = "SELECT LOWER(HEX(p.id)) AS id, p.product_number AS sku,
            COALESCE(pt.name, fallback.name, p.product_number) AS name,
            p.ean, p.stock";
        $rows = $this->db->fetchAllAssociative($sql.' '.$this->inventorySql().$where, $this->parameters($context)+$more);
        return array_map(static function (array $r): array {
            $r['stock'] = (int) $r['stock'];
            return $r;
        }, $rows);
    }

    public function search(string $query, Context $context): array
    {
        $query = trim($query);
        if ($query === '') { return []; }
        $param = $this->parameters($context);
        $param['exactEan'] = $query;
        $param['exactSku'] = $query;
        $param['sortEan'] = $query;
        $param['sortSku'] = $query;
        $param['extraBarcode'] = $query;
        $param['sortExtraBarcode'] = $query;
        $param['matchedExtraBarcode'] = $query;
        $param['likeSku'] = '%'.addcslashes($query, '%_\\').'%';
        $param['likeName'] = $param['likeSku'];
        $param['likeFallback'] = $param['likeSku'];
        // An extra barcode is an exact match; it never replaces the Shopware EAN.
        $sql = " AND (p.product_number = :exactSku OR p.ean = :exactEan OR EXISTS (
                SELECT 1 FROM ppobase_product_barcode barcode
                WHERE barcode.product_id = p.id AND barcode.barcode = :extraBarcode
            ) OR p.product_number LIKE :likeSku
            OR pt.name LIKE :likeName OR fallback.name LIKE :likeFallback)
            ORDER BY CASE WHEN p.ean = :sortEan OR EXISTS (
                SELECT 1 FROM ppobase_product_barcode matched
                WHERE matched.product_id = p.id AND matched.barcode = :sortExtraBarcode
            ) THEN 0 WHEN p.product_number = :sortSku THEN 1 ELSE 2 END,
            p.product_number LIMIT 20";
        $rows = $this->db->fetchAllAssociative(
            "SELECT LOWER(HEX(p.id)) AS id, p.product_number AS sku,
            COALESCE(pt.name, fallback.name, p.product_number) AS name, p.ean, p.stock,
            EXISTS (SELECT 1 FROM ppobase_product_barcode extra
                WHERE extra.product_id = p.id AND extra.barcode = :matchedExtraBarcode) AS extraBarcodeMatched "
            .$this->inventorySql().$sql, $param
        );
        foreach ($rows as &$row) {
            $row['stock'] = (int) $row['stock'];
            $row['extraBarcodeMatched'] = (bool) $row['extraBarcodeMatched'];
            $cost = $this->db->fetchAssociative(
                'SELECT supplier_price AS price, supplier_currency AS currency FROM ppobase_supplier_product WHERE product_id = :pid ORDER BY id LIMIT 1',
                ['pid' => Uuid::fromHexToBytes($row['id'])]
            );
            $row['purchasePrice'] = $cost && $cost['price'] !== null ? (float) $cost['price'] : null;
            $row['purchaseCurrency'] = $cost['currency'] ?? null;
        }
        return $rows;
    }

    /** Add an additional scannable barcode to one existing active physical product. */
    public function linkBarcode(string $barcode, string $productId, Context $context): array
    {
        $barcode = trim($barcode);
        if ($barcode === '' || mb_strlen($barcode) > 100 || preg_match('/[\x00-\x1F\x7F]/', $barcode)) {
            throw new \RuntimeException('Barcode must be between 1 and 100 printable characters.');
        }
        if (!Uuid::isValid($productId)) {
            throw new \RuntimeException('Invalid product ID.');
        }

        return $this->db->transactional(function () use ($barcode, $productId, $context): array {
            $products = $this->productsSql($context, ' AND p.id = :pid LIMIT 1',
                ['pid' => Uuid::fromHexToBytes($productId)]);
            if (!$products) {
                throw new \RuntimeException('Select an active physical product.');
            }

            // Avoid ambiguous scans against Shopware EANs and product numbers (including inactive products).
            $conflict = $this->db->fetchOne('SELECT LOWER(HEX(id)) FROM product
                WHERE version_id = :live AND (ean = :barcode OR product_number = :barcode) LIMIT 1', [
                    'live' => Uuid::fromHexToBytes(Defaults::LIVE_VERSION), 'barcode' => $barcode,
                ]);
            if ($conflict !== false) {
                throw new \RuntimeException('Barcode is already used as a Shopware EAN or SKU.');
            }
            $existing = $this->db->fetchOne(
                'SELECT LOWER(HEX(product_id)) FROM ppobase_product_barcode WHERE barcode = :barcode',
                ['barcode' => $barcode]
            );
            if ($existing !== false) {
                throw new \RuntimeException('This barcode is already linked to a product.');
            }
            try {
                // The unique barcode index also prevents concurrent duplicate assignments.
                $this->db->insert('ppobase_product_barcode', [
                    'id' => Uuid::fromHexToBytes(Uuid::randomHex()),
                    'product_id' => Uuid::fromHexToBytes($productId),
                    'barcode' => $barcode,
                    'created_by' => $this->actor($context),
                    'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.u'),
                ]);
            } catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
                throw new \RuntimeException('This barcode was just linked by another user.');
            }
            return ['barcode' => $barcode, 'product' => $products[0]];
        });
    }

    public function index(): array
    {
        return $this->db->fetchAllAssociative("SELECT LOWER(HEX(c.id)) id, c.reference, c.name, c.status,
            c.created_by createdBy, c.updated_by updatedBy, c.closed_by closedBy,
            c.created_at createdAt, c.updated_at updatedAt, c.closed_at closedAt,
            (SELECT COUNT(*) FROM ppobase_stocktaking_item i WHERE i.stocktaking_id=c.id) itemCount
            FROM ppobase_stocktaking c ORDER BY (c.status='draft') DESC, c.created_at DESC");
    }

    public function detail(string $id): array
    {
        $head = $this->db->fetchAssociative('SELECT LOWER(HEX(id)) id, reference, name, status,
            created_by createdBy, updated_by updatedBy, closed_by closedBy,
            created_at createdAt, updated_at updatedAt, closed_at closedAt
            FROM ppobase_stocktaking WHERE id=:id', ['id'=>Uuid::fromHexToBytes($id)]);
        if (!$head) { throw new \RuntimeException('Stocktaking not found.'); }
        $head['items'] = $this->db->fetchAllAssociative('SELECT LOWER(HEX(product_id)) productId,
            product_number sku, product_name name, ean, stock_at_count stockAtCount,
            counted_stock countedStock, purchase_price purchasePrice,
            purchase_currency purchaseCurrency, changed_by changedBy, updated_at updatedAt
            FROM ppobase_stocktaking_item WHERE stocktaking_id=:id ORDER BY updated_at DESC, id DESC',
            ['id'=>Uuid::fromHexToBytes($id)]);
        return $head;
    }

    private function assertDraft(string $id): void
    {
        $status = $this->db->fetchOne('SELECT status FROM ppobase_stocktaking WHERE id=:id FOR UPDATE',
            ['id'=>Uuid::fromHexToBytes($id)]);
        if ($status !== 'draft') { throw new \RuntimeException('Stocktaking is closed or unavailable.'); }
    }

    public function create(Context $context): array
    {
        return $this->db->transactional(function () use ($context): array {
            if ($this->db->fetchOne("SELECT id FROM ppobase_stocktaking WHERE active_lock=1 LIMIT 1")) {
                throw new \RuntimeException('Finish or delete the open stocktaking first.');
            }
            $id = Uuid::randomHex();
            // Generate a monotonic reference without an extra sequence table.
            // Use the highest surviving reference rather than row count (deleted drafts create gaps).
            $number = (int) $this->db->fetchOne("SELECT COALESCE(MAX(CAST(SUBSTRING(reference, 4) AS UNSIGNED)), 0) FROM ppobase_stocktaking");
            $reference = sprintf('ST-%05d', $number + 1);
            $this->db->insert('ppobase_stocktaking', ['id'=>Uuid::fromHexToBytes($id),
                'reference'=>$reference, 'name'=>'Warehouse count '.$reference,
                'status'=>'draft', 'active_lock'=>1, 'created_by'=>$this->actor($context),
                'updated_by'=>$this->actor($context), 'created_at'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s.u'),
                'updated_at'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s.u')]);
            return $this->detail($id);
        });
    }

    public function save(string $id, array $input, Context $context): array
    {
        $this->db->transactional(function () use ($id, $input, $context): void {
            $this->assertDraft($id);
            if (isset($input['name'])) {
                $name = trim((string) $input['name']);
                if ($name === '' || mb_strlen($name) > 255) { throw new \RuntimeException('Invalid stocktaking name.'); }
                $this->db->update('ppobase_stocktaking', ['name'=>$name], ['id'=>Uuid::fromHexToBytes($id)]);
            }
            if (isset($input['productId'])) {
                $pid = (string) $input['productId'];
                if (!Uuid::isValid($pid)) { throw new \RuntimeException('Invalid product ID.'); }
                $stock = filter_var($input['countedStock'] ?? null, FILTER_VALIDATE_INT);
                if ($stock === false || $stock < 0) { throw new \RuntimeException('Counted stock must be zero or a positive integer.'); }
                $products = $this->productsSql($context, ' AND p.id = :pid LIMIT 1',
                    ['pid'=>Uuid::fromHexToBytes($pid)]);
                if (!$products) { throw new \RuntimeException('Product is not an active physical product.'); }
                $product = $products[0];
                $existingRow = $this->db->fetchAssociative('SELECT stock_at_count, updated_at FROM ppobase_stocktaking_item
                    WHERE stocktaking_id=:sid AND product_id=:pid',
                    ['sid'=>Uuid::fromHexToBytes($id), 'pid'=>Uuid::fromHexToBytes($pid)]);
                $cost = $this->db->fetchAssociative('SELECT supplier_price price, supplier_currency currency
                    FROM ppobase_supplier_product WHERE product_id=:pid ORDER BY id LIMIT 1',
                    ['pid'=>Uuid::fromHexToBytes($pid)]);
                // Prevent stale overwrites when multiple employees count together.
                if (array_key_exists('expectedItemUpdatedAt', $input)) {
                    $expected = $input['expectedItemUpdatedAt'];
                    $current = $existingRow['updated_at'] ?? null;
                    if ($expected !== $current) {
                        throw new \RuntimeException('This count was changed by another user. Reload and scan again.');
                    }
                }
                $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s.u');
                $data = ['stocktaking_id'=>Uuid::fromHexToBytes($id), 'product_id'=>Uuid::fromHexToBytes($pid),
                    'stock_at_count'=>$existingRow !== false ? (int) $existingRow['stock_at_count'] : $product['stock'],
                    'counted_stock'=>$stock, 'product_number'=>$product['sku'], 'product_name'=>$product['name'],
                    'ean'=>$product['ean'], 'purchase_price'=>$cost['price'] ?? null,
                    'purchase_currency'=>$cost['currency'] ?? null, 'changed_by'=>$this->actor($context),
                    'updated_at'=>$now];
                if ($existingRow === false) { $data['id'] = Uuid::fromHexToBytes(Uuid::randomHex());
                    $this->db->insert('ppobase_stocktaking_item', $data);
                } else { unset($data['stocktaking_id'], $data['product_id']);
                    $this->db->update('ppobase_stocktaking_item', $data,
                        ['stocktaking_id'=>Uuid::fromHexToBytes($id), 'product_id'=>Uuid::fromHexToBytes($pid)]);
                }
            }
            $this->db->update('ppobase_stocktaking', ['updated_by'=>$this->actor($context),
                'updated_at'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s.u')], ['id'=>Uuid::fromHexToBytes($id)]);
        });
        return $this->detail($id);
    }

    public function delete(string $id): void
    {
        $this->db->transactional(function () use ($id): void {
            $this->assertDraft($id);
            $this->db->delete('ppobase_stocktaking', ['id'=>Uuid::fromHexToBytes($id)]);
        });
    }

    public function removeItem(string $id, string $productId, Context $context): array
    {
        $this->db->transactional(function () use ($id, $productId, $context): void {
            $this->assertDraft($id);
            $this->db->delete('ppobase_stocktaking_item', ['stocktaking_id'=>Uuid::fromHexToBytes($id),
                'product_id'=>Uuid::fromHexToBytes($productId)]);
            $this->db->update('ppobase_stocktaking', ['updated_at'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s.u'),
                'updated_by'=>$this->actor($context)], ['id'=>Uuid::fromHexToBytes($id)]);
        });
        return $this->detail($id);
    }

    public function preview(string $id, Context $context): array
    {
        $head = $this->detail($id);
        if ($head['status'] !== 'draft') { throw new \RuntimeException('Stocktaking is already closed.'); }
        $inventory = $this->productsSql($context);
        $counts = array_column($head['items'], null, 'productId');
        $uncounted = []; $changed = [];
        foreach ($inventory as $product) {
            if (!isset($counts[$product['id']])) {
                $uncounted[] = $product;
            } elseif ((int) $counts[$product['id']]['stockAtCount'] !== $product['stock']) {
                $changed[] = ['productId'=>$product['id'], 'sku'=>$product['sku'],
                    'countedAtStock'=>(int) $counts[$product['id']]['stockAtCount'],
                    'currentStock'=>$product['stock']];
            }
        }
        return ['counted'=>count($head['items']), 'uncounted'=>count($uncounted),
            'uncountedWithStock'=>count(array_filter($uncounted, static fn (array $p) => $p['stock'] !== 0)),
            'stockChanged'=>$changed, 'totalProducts'=>count($inventory),
            'unavailableCounted'=>count(array_diff(array_keys($counts), array_column($inventory, 'id'))),
            'confirmationToken'=>$this->confirmationToken($inventory, $counts)];
    }

    private function confirmationToken(array $inventory, array $counts): string
    {
        // Detect any inventory, stock, or counted-quantity change since preview.
        $parts = [];
        foreach ($inventory as $product) {
            $parts[] = $product['id'].':'.$product['stock'].':'.($counts[$product['id']]['countedStock'] ?? '-');
        }
        sort($parts, SORT_STRING);
        return hash('sha256', implode('|', $parts));
    }

    public function book(string $id, array $approval, Context $context): array
    {
        // Default to the safe mode even when an older client omits the option.
        $mode = $approval['bookMode'] ?? 'counted';
        if (!in_array($mode, ['counted', 'all'], true)) {
            throw new \RuntimeException('Invalid stock booking mode.');
        }
        if (($approval['confirmStockChanges'] ?? false) !== true ||
            ($mode === 'all' && ($approval['confirmUncountedZero'] ?? false) !== true)) {
            throw new \RuntimeException('Explicit confirmation is required for this stock booking mode.');
        }
        return $this->db->transactional(function () use ($id, $approval, $context, $mode): array {
            $this->assertDraft($id);
            $head = $this->detail($id);
            // Lock inventory rows until the entire stock booking has completed.
            if (!$head['items']) { throw new \RuntimeException('Count at least one product before booking.'); }
            $inventory = $this->productsSql($context);
            $this->db->executeQuery('SELECT p.id FROM product p WHERE p.version_id=:live FOR UPDATE',
                ['live'=>Uuid::fromHexToBytes(Defaults::LIVE_VERSION)])->fetchAllAssociative();
            $counts = array_column($head['items'], null, 'productId');
            $uncounted = 0; $changed = 0;
            foreach ($inventory as $product) {
                if (!isset($counts[$product['id']])) { $uncounted++; }
                elseif ((int) $counts[$product['id']]['stockAtCount'] !== $product['stock']) { $changed++; }
            }
            // Revalidate the preview totals after taking locks to prevent stale approval.
            if ($uncounted !== (int) ($approval['expectedUncounted'] ?? -1) ||
                $changed !== (int) ($approval['expectedChanged'] ?? -1) ||
                count($inventory) !== (int) ($approval['expectedTotal'] ?? -1) ||
                !hash_equals($this->confirmationToken($inventory, $counts), (string) ($approval['confirmationToken'] ?? ''))) {
                throw new \RuntimeException('Inventory changed. Review the booking preview and confirm again.');
            }
            if (count(array_diff(array_keys($counts), array_column($inventory, 'id'))) > 0) {
                throw new \RuntimeException('A counted product is no longer active/physical. Remove it and review the count.');
            }
            foreach ($inventory as $product) {
                // In counted-only mode, never modify or log an uncounted product.
                if ($mode === 'counted' && !isset($counts[$product['id']])) { continue; }
                $new = isset($counts[$product['id']]) ? (int) $counts[$product['id']]['countedStock'] : 0;
                $old = $product['stock'];
                if ($old === $new) { continue; }
                // Product repository update keeps Shopware stock/indexing events intact.
                $this->products->update([['id'=>$product['id'], 'stock'=>$new]], $context);
                $this->bookings->create([['id'=>Uuid::randomHex(), 'productId'=>$product['id'],
                    'oldStock'=>$old, 'newStock'=>$new, 'stockChange'=>$new-$old,
                    'reason'=>'Stocktaking '.$head['reference'],
                    'notes'=>isset($counts[$product['id']]) ? 'Physical count' : 'Not counted: set to zero',
                    'referenceType'=>'stocktaking', 'referenceId'=>$id,
                    'userName'=>$this->actor($context), 'bookedAt'=>date(DATE_ATOM)]], $context);
                $this->logs->log('product_stock', $product['id'], 'stocktaking_booked', $context,
                    $head['reference'].': '.$product['sku'].' '.$old.' → '.$new,
                    $head['reference'], ['stock'=>$old], ['stock'=>$new]);
            }
            $this->db->update('ppobase_stocktaking', ['status'=>'booked', 'active_lock'=>null,
                'closed_by'=>$this->actor($context), 'closed_at'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s.u'),
                'updated_by'=>$this->actor($context), 'updated_at'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s.u')],
                ['id'=>Uuid::fromHexToBytes($id)]);
            return $this->detail($id);
        });
    }
}
