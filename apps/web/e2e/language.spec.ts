import AxeBuilder from '@axe-core/playwright';
import { choose, expect, mockApi, problem, SESSION, test, type Page } from './fixtures';

/** A14 (doc 56, D-161, D-170): English and Indonesian, per account; before sign-in, per device. */
const inLanguage = (locale: 'en' | 'id' | null) => ({ ...SESSION, user: { ...SESSION.user, locale } });
const signedOut = (page: Page) => mockApi(page, '/auth/me', problem(401, 'UNAUTHENTICATED', 'Authentication required'));

async function expectNoOverflow(page: Page) {
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
}

test('an account in Indonesian gets the frame, menus, lists and statuses in Indonesian, with the same figures', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: inLanguage('id') });
  await page.goto('/materials');
  await expect(page.locator('html')).toHaveAttribute('lang', 'id');
  await expect(page.getByRole('heading', { level: 1, name: 'Bahan' })).toBeVisible();
  await expect(page.locator('#main').getByRole('link', { name: 'Penerimaan Bahan Baku' })).toBeVisible();
  await expect(page.getByRole('link', { name: 'Langsung ke isi halaman' })).toBeAttached();

  // a page is found by the name colleagues still use
  await page.keyboard.press('Control+k');
  await page.getByRole('combobox', { name: 'Cari' }).fill('material issue');
  await expect(page.getByRole('option').first()).toContainText('Pengeluaran Bahan');
  await page.keyboard.press('Escape');

  await page.goto('/system/notifications');
  await expect(page.getByRole('heading', { level: 1, name: 'Notifikasi' })).toBeVisible();
  // dates keep one format in both languages (D-161)
  await expect(page.locator('#main time').first()).toHaveText('09 Oct, 09:15 WIB');
  expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
});

test('the account menu changes the language at once and stores it with the account', async ({ page }) => {
  let stored: unknown;
  await page.route('**/api/v1/auth/locale', (route) => {
    stored = route.request().postDataJSON();
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(inLanguage('id')) });
  });
  await page.goto('/materials');
  await page.getByRole('button', { name: /Account menu/ }).click();
  await expect(page.getByRole('menuitemradio', { name: 'English' })).toBeChecked();
  await page.getByRole('menuitemradio', { name: 'Indonesia' }).click();
  await expect(page.getByRole('heading', { level: 1, name: 'Bahan' })).toBeVisible();
  expect(stored).toEqual({ locale: 'id' });
});

test('a language that could not be stored is not shown as chosen', async ({ page }) => {
  await mockApi(page, '/auth/locale', problem(503, 'RETRYABLE_CONFLICT', 'Conflicting change in progress'));
  await page.goto('/materials');
  await page.getByRole('button', { name: /Account menu/ }).click();
  await page.getByRole('menuitemradio', { name: 'Indonesia' }).click();
  await expect(page.getByText('The language could not be changed. Try again.', { exact: true })).toBeVisible();
  await expect(page.getByRole('heading', { level: 1, name: 'Materials' })).toBeVisible();
});

test('before sign-in the device decides, and the account takes over afterwards', async ({ page }) => {
  await signedOut(page);
  await page.goto('/login');
  await expect(page.getByRole('heading', { name: 'Sign in' })).toBeVisible();
  await page.getByRole('button', { name: 'Indonesia' }).click();
  await expect(page.getByRole('heading', { name: 'Login' })).toBeVisible();
  await page.reload();
  await expect(page.getByRole('heading', { name: 'Login' })).toBeVisible();
  // the messages of the form follow too
  await page.getByRole('button', { name: 'Login', exact: true }).click();
  await expect(page.getByText('Isi password Anda.').first()).toBeVisible();
  expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);

  await mockApi(page, '/auth/login', { status: 200, json: inLanguage('en') });
  await page.getByLabel('Email').fill('review.user@example.test');
  await page.getByLabel('Password').fill('a-long-test-password');
  await mockApi(page, '/auth/me', { status: 200, json: inLanguage('en') });
  await page.getByRole('button', { name: 'Login', exact: true }).click();
  await expect(page.locator('html')).toHaveAttribute('lang', 'en');
});

test('a signed-in user who changes the language on the two-step page keeps it (stored, not only on the device)', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: inLanguage('id') });
  await mockApi(page, '/auth/mfa', { status: 200, json: { data: { enrolled: true, required: true, enrolledAt: null, recoveryCodesLeft: 8 } } });
  let stored: unknown;
  await page.route('**/api/v1/auth/locale', (route) => {
    stored = route.request().postDataJSON();
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(inLanguage('en')) });
  });
  await page.goto('/mfa');
  await expect(page.getByRole('heading', { name: 'Login dua langkah aktif' })).toBeVisible();
  await page.getByRole('button', { name: 'English' }).click();
  await expect(page.getByRole('heading', { name: 'Two-step sign-in is on' })).toBeVisible();
  expect(stored).toEqual({ locale: 'en' });
});

test('the bell and a refused request speak Indonesian; a message without a key stays English', async ({ page }) => {
  await mockApi(page, '/auth/me', { status: 200, json: inLanguage('id') });
  const row = { severity: 'INFO', actionRequired: false, deepLink: null, createdAt: '2026-10-09T02:15:00Z', readAt: null };
  await mockApi(page, '/inbox', {
    status: 200,
    json: {
      data: [
        {
          ...row,
          id: '00000000-0000-7000-8000-00000000d001',
          kind: 'approval.rejected',
          title: 'Rejected: ADJ-1',
          body: 'Budi rejected your stock adjustment. Reason: Salah rak',
          message: { key: 'inbox.rejectedBecause', params: { document: 'ADJ-1', person: 'Budi', kind: 'stock_adjustment', reason: 'Salah rak' } },
        },
        { ...row, id: '00000000-0000-7000-8000-00000000d002', kind: 'system.older', title: 'An older message', body: 'Kept as it was written.', message: null },
      ],
      meta: { unread: 2, actionRequired: 0 },
    },
  });
  await page.goto('/system/notifications');
  await expect(page.getByText('Budi menolak koreksi stok Anda. Alasan: Salah rak')).toBeVisible();
  await expect(page.getByText('Kept as it was written.')).toBeVisible();

  await signedOut(page);
  await mockApi(
    page,
    '/auth/login',
    problem(503, 'RETRYABLE_CONFLICT', 'Conflicting change in progress', {
      detail: 'Another change to the same records was in progress. Nothing was changed; please retry.',
      message: { key: 'problem.retry', params: {} },
      reference: 'ab12-cd34',
    }),
  );
  await page.goto('/login');
  await page.getByLabel('Email').fill('review.user@example.test');
  await page.getByLabel('Password').fill('a-long-test-password');
  await page.getByRole('button', { name: 'Login', exact: true }).click();
  await expect(page.getByText('Data yang sama sedang diubah orang lain. Tidak ada yang berubah; coba lagi. Referensi ab12-cd34.')).toBeVisible();
});

test.describe('a browser in Indonesian', () => {
  test.use({ locale: 'id-ID' });

  test('opens the sign-in page in Indonesian, also on a phone', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    await signedOut(page);
    await page.goto('/login');
    await expect(page.getByRole('heading', { name: 'Login' })).toBeVisible();
    await expectNoOverflow(page);
  });

  test('a phone shows the longer Indonesian names without sideways scrolling', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 });
    // no choice and no default yet: the device's language
    await mockApi(page, '/auth/me', { status: 200, json: inLanguage(null) });
    await page.goto('/quality');
    await expect(page.getByRole('heading', { level: 1, name: 'Kualitas' })).toBeVisible();
    await expectNoOverflow(page);
    await page.getByRole('button', { name: 'Menu', exact: true }).click();
    await expect(page.getByRole('dialog').getByRole('link', { name: 'Antrean QC' })).toBeVisible();
  });
});

/* PR-3: the materials, stock, work order and MRP screens. */
const ID = (n: number) => `00000000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const as = (permissions: string[]) => ({ status: 200, json: { ...inLanguage('id'), permissions } });
const rows = (data: unknown[]) => ({
  status: 200,
  json: { data, meta: { total: data.length, page: { number: 1, size: 20 }, asOf: '2026-11-15T02:00:00Z', timezone: 'Asia/Jakarta' } },
});

test('stock in Indonesian: headings, status, a transfer checked and refused on the form', async ({ page }) => {
  await mockApi(page, '/auth/me', as(['inventory.stock.view', 'materials.transfer.post', 'master.org.view']));
  await mockApi(page, '/query/core.plants?*', rows([]));
  await mockApi(
    page,
    '/query/core.locations?*',
    rows([{ id: ID(8), code: 'RM-A02', name: 'Rack A02', plantCode: 'P1', locationType: 'RM_WAREHOUSE', status: 'ACTIVE', version: 1 }]),
  );
  await mockApi(
    page,
    '/query/inventory.stock?*',
    rows([
      {
        id: ID(1),
        code: ID(1),
        version: 1,
        plantId: ID(2),
        plantCode: 'P1',
        warehouseCode: 'RM-WH',
        workCenterCode: null,
        locationId: ID(3),
        locationCode: 'RM-A01',
        locationType: 'RM_WAREHOUSE',
        itemId: ID(4),
        itemCode: 'COIL-SPCC-12',
        itemName: 'SPCC coil',
        lotId: null,
        lotNo: null,
        ownership: 'OWN',
        ownerCode: null,
        supplierLotNo: null,
        stockStatus: 'UNRESTRICTED',
        qty: '1250.5',
        availableQty: '1000',
        uomCode: 'KG',
        uomDecimals: 3,
      },
    ]),
  );
  await page.goto('/inventory/stock-overview');
  await expect(page.getByRole('heading', { level: 1, name: 'Ringkasan Stok' })).toBeVisible();
  const table = page.getByRole('table');
  await expect(table.getByRole('columnheader', { name: 'Stok fisik' })).toBeVisible();
  await expect(table.getByText('Siap pakai')).toBeVisible();
  await expect(table.getByText('Gudang bahan')).toBeVisible();
  await expect(table.getByText('Tanpa lot')).toBeVisible();
  await expect(table).toContainText('1,250.500'); // figures keep one format (D-161)

  await page
    .getByRole('button', { name: /^Transfer/ })
    .first()
    .click();
  const form = page.getByRole('dialog', { name: 'Transfer COIL-SPCC-12' });
  await choose(page, form.getByRole('combobox', { name: 'Ke lokasi' }), /RM-A02/);
  await form.getByLabel('Jumlah').fill('1200');
  await form.getByRole('button', { name: 'Transfer', exact: true }).click();
  await expect(form.getByRole('button', { name: 'Di sini hanya tersedia 1,000.000 KG; sisanya sudah dialokasikan.' })).toBeVisible();
});

test('a work order in Indonesian: what keeps it open and why its reconciliation is not final', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await mockApi(page, '/auth/me', as(['planning.wo.view', 'planning.wo.post', 'planning.wo_close_exception.request_correction']));
  await page.route(/\/api\/v1\/planning\/work-orders\/[^/]+$/, (route) =>
    route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({
        data: {
          id: ID(1),
          code: 'WO-P1-2026-0002',
          version: 5,
          status: 'IN_PROGRESS',
          plantId: ID(2),
          plantCode: 'P1',
          itemId: ID(3),
          itemCode: 'BRK-A100',
          itemName: 'Bracket front A100',
          qty: '1000',
          uomCode: 'PCS',
          dueDate: '2026-11-25',
          reasonCode: 'URGENT_ORDER',
          createdAt: '2026-11-12T07:00:00Z',
          materials: [],
          plantToday: '2026-11-15',
          closeBlockers: ['material is still at production; return it, or ask for a close exception.'],
          atProduction: [{ locationCode: 'MAP-PRS-200', itemCode: 'COIL-SPCC-12', lotNo: 'L2611-0001', qty: '15', uomCode: 'KG' }],
        },
      }),
    }),
  );
  await mockApi(
    page,
    '/query/recon.wo_results?*',
    rows([
      {
        id: ID(5),
        versionNo: 2,
        postings: 3,
        uomCode: 'PCS',
        theoreticalQty: '1010',
        accountedQty: '1000',
        goodQty: '990',
        gyv: '10',
        gyvPct: '1',
        gyvStatus: 'PROVISIONAL',
        gyvBreach: null,
        pvs: null,
        pvsPct: null,
        pvsStatus: 'NOT_CALCULABLE',
        umvKg: null,
        umvPct: null,
        umvStatus: 'NOT_CALCULABLE',
        umvBreach: null,
        missing: 'standard yield of the routing; weighed scrap or "No scrap"',
        notFinalBecause: 'work order not closed',
        caseCode: null,
        calculatedByName: null,
        calculatedAt: '2026-11-15T02:00:00Z',
      },
    ]),
  );
  await page.goto(`/ppic/work-orders?order=${ID(1)}`);
  await expect(page.getByText('Masih ada bahan di produksi; kembalikan, atau minta pengecualian tutup.')).toBeVisible();
  await expect(page.getByText('Pesanan customer mendesak')).toBeVisible();
  await expect(page.getByText('Belum final: work order belum ditutup.')).toBeVisible();
  await expect(page.getByText('Belum bisa dihitung tanpa: yield standar di routing; scrap yang ditimbang atau "Tidak ada scrap".')).toBeVisible();
  await expect(page.getByRole('button', { name: 'Tutup work order' })).toBeDisabled();
  await expectNoOverflow(page);
  expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
});

test('an approved reversal says so in Indonesian', async ({ page }) => {
  await mockApi(page, '/auth/me', as(['inventory.reversal.view', 'inventory.reversal.approve', 'inventory.stock.view']));
  const request = {
    id: ID(2),
    code: null,
    version: 1,
    status: 'SUBMITTED',
    plantId: ID(3),
    plantCode: 'P1',
    effectiveDate: '2026-11-07',
    reason: 'Salah rak',
    originalId: ID(1),
    originalCode: 'RCV-P1-2026-0001',
    originalType: 'RM_RECEIPT',
    originalDate: '2026-11-06',
    requestedById: ID(8),
    requestedByName: 'Materials PIC',
    submittedAt: '2026-11-07T01:00:00Z',
  };
  await mockApi(page, '/query/inventory.reversals?*', rows([request]));
  await mockApi(page, '/query/inventory.movements?*', rows([]));
  await mockApi(page, '/inventory/reversals/*/approve', { status: 200, json: { data: { documentId: ID(2), docNo: 'REV-P1-2026-0001', replayed: false } } });
  await page.goto(`/inventory/reversals?request=${ID(2)}`);
  await expect(page.getByText('Membatalkan penerimaan RCV-P1-2026-0001: Salah rak')).toBeVisible();
  await page.getByRole('button', { name: 'Setujui', exact: true }).click();
  await expect(page.getByText('Reversal disetujui dan diposting')).toBeVisible();
});

/* PR-4: production, rework and QC. */
test('a run in Indonesian on a phone: the consumption is checked, then posted', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await mockApi(page, '/auth/me', as(['production.run.view', 'production.run.post', 'production.posting.view', 'production.posting.post']));
  await mockApi(
    page,
    '/query/production.postings?*',
    rows([
      {
        id: ID(60),
        code: 'PRD-P1-2026-0001',
        version: 1,
        status: 'POSTED',
        runId: ID(1),
        uomCode: 'PCS',
        productionDate: '2026-11-12',
        goodQty: '100',
        ngReworkQty: '0',
        ngRejectQty: '0',
        scrapSummary: null,
        outputLotNo: null,
        provisional: true,
        reconCaseCode: 'RC-P1-2026-0001',
        theoreticalQty: null,
        gyvStatus: 'NOT_CALCULABLE',
        umvStatus: 'NOT_CALCULABLE',
        varianceMissing: 'weighed scrap or "No scrap"',
        overReported: false,
        correctsCode: null,
        postedAt: '2026-11-12T07:00:00Z',
      },
    ]),
  );
  await mockApi(page, '/query/core.items?*', rows([]));
  await mockApi(page, '/production/runs/*', {
    status: 200,
    json: {
      data: {
        id: ID(1),
        code: 'RUN-P1-2026-0001',
        version: 1,
        status: 'OPEN',
        plantId: ID(2),
        plantCode: 'P1',
        workOrderCode: 'WO-P1-2026-0002',
        itemCode: 'BRK-A100',
        itemName: 'Bracket front A100',
        itemType: 'FINISHED',
        uomCode: 'PCS',
        uomDecimals: 0,
        inspectionRequired: true,
        workCenterCode: 'PRS-200',
        machineCode: null,
        goodQty: '100',
        ngReworkQty: '0',
        ngRejectQty: '0',
        postings: 1,
        openedAt: '2026-11-12T06:00:00Z',
        atWorkCenter: [
          { itemId: ID(20), itemCode: 'COIL-SPCC-12', itemName: 'SPCC coil', lotId: ID(30), lotNo: 'L2611-0001', qty: '335.5', uomCode: 'KG', uomDecimals: 3 },
        ],
      },
    },
  });
  await mockApi(page, '/production/postings', { status: 201, json: { data: { docNo: 'PRD-P1-2026-0002', replayed: false, lotNo: 'L2611-0009' } } });
  await page.goto(`/production/runs?run=${ID(1)}`);
  await expect(page.getByText('Belum ada: scrap yang ditimbang atau "Tidak ada scrap"')).toBeVisible();
  await expect(page.getByText('Sementara · RC-P1-2026-0001')).toBeVisible();
  await page.getByRole('button', { name: 'Tambah bahan terpakai' }).click();
  await choose(page, page.getByRole('combobox', { name: 'Bahan dan lot 1' }), 'COIL-SPCC-12 · L2611-0001 · 335.500 KG di sini');
  await choose(page, page.getByRole('combobox', { name: 'Cara ukur 1' }), 'Sisanya ditimbang');
  await page.getByRole('textbox', { name: 'Sisa bahan 1 (KG)' }).fill('400');
  await page.getByRole('textbox', { name: 'Bukti ukur 1' }).fill('Timbangan S-01');
  await page.getByRole('textbox', { name: 'Good (PCS)' }).fill('950');
  await page.getByRole('button', { name: 'Posting produksi', exact: true }).click();
  await expect(page.getByText('COIL-SPCC-12 L2611-0001: sisanya harus kurang dari 335.500 KG yang ada di sini.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Sisa bahan 1 (KG)' }).fill('15');
  await page.getByRole('button', { name: 'Posting produksi', exact: true }).click();
  const dialog = page.getByRole('alertdialog', { name: 'Posting good 950, NG 0 PCS untuk RUN-P1-2026-0001?' });
  await expect(dialog).toContainText('1 baris bahan terpakai; produksi yang sudah diposting hanya bisa dibetulkan lewat reversal.');
  await dialog.getByRole('button', { name: 'Posting produksi' }).click();
  await expect(page.getByText('PRD-P1-2026-0002 diposting, lot hasil L2611-0009')).toBeVisible();
  await expectNoOverflow(page);
  expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
});

test('a QC decision in Indonesian: returned goods, the reasons, and an approved release', async ({ page }) => {
  await mockApi(
    page,
    '/auth/me',
    as(['quality.inspection.view', 'quality.inspection.post', 'quality.inspection.submit', 'quality.disposition_release.approve']),
  );
  const lot = {
    id: ID(1),
    code: 'BRK-A100',
    version: 1,
    plantId: ID(2),
    plantCode: 'P1',
    locationCode: 'QC-IN',
    locationType: 'QC_AREA',
    itemCode: 'BRK-A100',
    itemName: 'Bracket front A100',
    itemType: 'FINISHED',
    lotNo: 'L2611-0001',
    stockStatus: 'PENDING_QC',
    qty: '20',
    uomCode: 'PCS',
    uomDecimals: 0,
    updatedAt: '2026-11-13T07:37:00Z',
  };
  await mockApi(page, '/query/inventory.stock?*', rows([lot]));
  await mockApi(page, `/quality/stock-lines/${ID(1)}/origins`, {
    status: 200,
    json: { data: { customerReturnQty: '0', repairedQty: '5', productionQty: '15' } },
  });
  await page.goto(`/quality/pending-qc?line=${ID(1)}`);
  await expect(page.getByText('5 PCS kembali dari repair, 15 PCS dari produksi. Putuskan satu kelompok per kali, sesuai urutan ini.')).toBeVisible();
  await page.getByRole('textbox', { name: 'Hold (PCS)' }).fill('2');
  await page.getByRole('button', { name: 'Posting keputusan' }).click();
  await expect(page.getByText('Hold: pilih alasannya.')).toBeVisible();
  await choose(page, page.getByRole('combobox', { name: 'Alasan Hold' }), 'Dimensi di luar toleransi');
  await page.getByRole('textbox', { name: 'Loloskan (PCS)' }).fill('3');
  await page.getByRole('button', { name: 'Posting keputusan' }).click();
  await expect(page.getByRole('alertdialog', { name: 'Posting Loloskan 3, Hold 2 PCS untuk BRK-A100 · L2611-0001?' })).toBeVisible();

  await mockApi(
    page,
    '/query/quality.dispositions?*',
    rows([
      {
        id: ID(80),
        code: 'BRK-A100',
        docNo: null,
        version: 1,
        status: 'SUBMITTED',
        outOfPolicy: true,
        plantCode: 'P1',
        itemCode: 'BRK-A100',
        itemName: 'Bracket front A100',
        lotNo: 'L2611-0001',
        fromStatus: 'HOLD',
        releasedQty: '20',
        holdQty: '0',
        reworkQty: '0',
        rejectQty: '0',
        uomCode: 'PCS',
        note: 'Diterima customer',
        reasons: 'Release — Diterima customer',
        requestedById: ID(72),
        requestedByName: 'Inspector',
        at: '2026-11-13T08:00:00Z',
      },
    ]),
  );
  await mockApi(page, '/quality/release-requests/*/approve', { status: 201, json: { data: { documentId: ID(80), docNo: 'QCD-P1-2026-0002' } } });
  await page.goto(`/quality/inspection-lots?request=${ID(80)}`);
  await expect(page.getByRole('heading', { level: 1, name: 'Permintaan pelolosan BRK-A100' })).toBeVisible();
  await expect(page.getByText('Lolos — Diterima customer')).toBeVisible();
  await page.getByRole('button', { name: 'Setujui', exact: true }).click();
  await expect(page.getByText('Pelolosan disetujui dan diposting')).toBeVisible();
});

/* PR-5: FG warehouse, delivery and demand. */
test('a shipment in Indonesian on a phone: checked, confirmed and posted', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await mockApi(page, '/auth/me', as(['delivery.shipment.view', 'delivery.shipment.post', 'master.org.view', 'master.part.view']));
  await mockApi(page, '/query/core.customers?*', rows([{ id: ID(70), code: 'OEM-A', name: 'Sample OEM customer A', status: 'ACTIVE', version: 1 }]));
  await mockApi(page, '/delivery/staged?*', {
    status: 200,
    json: {
      data: [
        {
          scheduleLineId: ID(1),
          soNo: 'SO-P1-2026-0002',
          lineNo: 1,
          scheduleNo: 1,
          requirementDate: '2026-11-19',
          customerPoNo: 'PO-7',
          itemCode: 'BRK-A100',
          itemName: 'Bracket front A100',
          stockLineId: ID(101),
          locationCode: 'STG-01',
          lotNo: 'L2611-0001',
          stagedQty: '200',
          outstandingQty: '300',
          uomCode: 'PCS',
          uomDecimals: 0,
        },
      ],
    },
  });
  await mockApi(page, '/delivery/shipments', { status: 201, json: { data: { documentId: ID(80), docNo: 'SHP-P1-2026-0001', replayed: false } } });
  await page.goto('/delivery/shipments?new=1');
  await choose(page, page.getByRole('combobox', { name: 'Customer' }), /OEM-A/);
  await expect(page.getByRole('heading', { name: 'Di staging untuk OEM-A' })).toBeVisible();
  await expect(page.getByText('BRK-A100 · tenggat 19 Nov 2026 · PO PO-7')).toBeVisible();
  const qty = page.getByRole('textbox', { name: 'Kirim SO-P1-2026-0002 1/1 L2611-0001 (PCS)' });
  await qty.fill('250');
  await page.getByRole('button', { name: 'Kirim', exact: true }).click();
  await expect(page.getByText('SO-P1-2026-0002 1/1 L2611-0001: hanya 200 PCS yang di staging untuknya.')).toBeVisible();
  await qty.fill('150');
  await page.getByRole('textbox', { name: 'Nomor kendaraan' }).fill('B 1234 XYZ');
  await page.getByRole('button', { name: 'Kirim', exact: true }).click();
  await page.getByRole('alertdialog', { name: 'Kirim 1 baris ke OEM-A dengan B 1234 XYZ?' }).getByRole('button', { name: 'Kirim' }).click();
  await expect(page.getByText('SHP-P1-2026-0001 dikirim')).toBeVisible();
  await expectNoOverflow(page);
  expect((await new AxeBuilder({ page }).analyze()).violations).toEqual([]);
});

test('lists in Indonesian: what a shipment carried, and a forecast version', async ({ page }) => {
  await mockApi(page, '/auth/me', as(['delivery.shipment.view', 'demand.forecast.view']));
  await mockApi(
    page,
    '/query/delivery.shipments?*',
    rows([
      {
        id: ID(1),
        code: 'SHP-P1-2026-0001',
        version: 1,
        status: 'POSTED',
        plantCode: 'P1',
        customerCode: 'OEM-A',
        customerName: 'Sample OEM customer A',
        vehicleNo: null,
        driverName: null,
        lines: 1,
        orders: null,
        replacement: true,
        shipped: 'NUT-M8 no lot 20 PCS (replaces CRT-P1-2026-0001)',
        note: null,
        postedByName: 'Delivery',
        postedAt: '2026-11-14T02:00:00Z',
      },
    ]),
  );
  await page.goto('/delivery/shipments');
  await expect(page.getByRole('heading', { level: 1, name: 'Surat Jalan' })).toBeVisible();
  await expect(page.getByRole('table').getByText('Barang pengganti')).toBeVisible();
  await page
    .getByRole('button', { name: /^Lihat SHP-P1-2026-0001/ })
    .first()
    .click();
  await expect(page.getByText('NUT-M8 tanpa lot 20 PCS (mengganti CRT-P1-2026-0001)')).toBeVisible();

  await mockApi(page, '/demand/forecast-versions/*', {
    status: 200,
    json: {
      data: {
        id: ID(5),
        code: 'FC-P1-2026-0001',
        version: 1,
        status: 'ACTIVE',
        plantCode: 'P1',
        customerId: ID(70),
        customerCode: 'OEM-A',
        customerName: 'Sample OEM customer A',
        lines: [
          {
            id: ID(6),
            customerItemId: ID(7),
            customerPartNo: 'A-100',
            itemCode: 'BRK-A100',
            itemName: 'Bracket',
            uomCode: 'PCS',
            uomDecimals: 0,
            weekStart: '2026-11-16',
            qty: '1200',
            firmQty: '300',
            netQty: '900',
          },
        ],
      },
    },
  });
  await page.goto(`/demand/forecast?version=${ID(5)}`);
  const table = page.getByRole('table', { name: 'Forecast dan permintaan firm per minggu' });
  await expect(table.getByRole('columnheader', { name: 'Forecast bersih' })).toBeVisible();
  await expect(table).toContainText('1,200 PCS');
  await expect(page.getByText('Aktif', { exact: true })).toBeVisible();
});
