import { test, expect } from "@playwright/test";
import { spawn, spawnSync } from "node:child_process";
import { mkdtempSync, writeFileSync, rmSync } from "node:fs";
import { tmpdir } from "node:os";
import path from "node:path";
import net from "node:net";
import { fileURLToPath } from "node:url";

const directory = path.dirname(fileURLToPath(import.meta.url));
const appDir = path.resolve(directory, "../..");
test.describe.configure({ mode: "serial" });
let tempDir, environment, server;
test.setTimeout(120_000);

test.beforeAll(async () => {
  // Fresh migrations and fixture preparation need their own CI setup budget.
  test.setTimeout(120000);
  tempDir = mkdtempSync(path.join(tmpdir(), "supplier-connection-browser-"));
  const database = path.join(tempDir, "database.sqlite");
  writeFileSync(database, "");
  const port = await new Promise((resolve) => {
    const socket = net.createServer();
    socket.listen(0, "127.0.0.1", () => {
      const selected = socket.address().port;
      socket.close(() => resolve(selected));
    });
  });
  environment = {
    ...process.env,
    APP_ENV: "testing",
    APP_DEBUG: "true",
    APP_URL: `http://127.0.0.1:${port}`,
    APP_CONFIG_CACHE: path.join(tempDir, "config.php"),
    APP_FORCE_HTTPS: "false",
    TRUSTED_HOSTS: "",
    DB_CONNECTION: "sqlite",
    DB_DATABASE: database,
    DB_URL: "",
    SESSION_DRIVER: "database",
    SESSION_ENCRYPT: "false",
    SESSION_CONNECTION: "sqlite",
    SESSION_TABLE: "sessions",
    CACHE_STORE: "array",
    QUEUE_CONNECTION: "database",
    TELEGRAM_BOT_TOKEN: "",
    TELEGRAM_ADMIN_CHAT_ID: "",
    MAIL_MAILER: "array",
    ADMIN_ALLOWED_LOGINS: "",
    BCRYPT_ROUNDS: "4",
  };
  run([path.join(directory, "fixtures/supplier-connection.php"), "prepare"]);
  run([path.join(directory, "fixtures/supplier-connection.php")]);
  server = spawn(
    "php",
    [
      "-S",
      `127.0.0.1:${port}`,
      "-t",
      "public",
      path.join(directory, "laravel-browser-router.php"),
    ],
    { cwd: appDir, env: environment, stdio: "ignore" }
  );
  const deadline = Date.now() + 15000;
  while (Date.now() < deadline) {
    try {
      if ((await fetch(environment.APP_URL + "/admin/login")).ok) return;
    } catch {}
    await new Promise((resolve) => setTimeout(resolve, 100));
  }
  throw new Error("Disposable supplier connection server did not start.");
});

test.afterAll(async () => {
  if (server && server.exitCode === null) {
    await new Promise((resolve) => {
      server.once("exit", resolve);
      server.kill();
    });
  }
  if (tempDir) rmSync(tempDir, { recursive: true, force: true });
});

test("supplier creation confirms password without losing the unsaved API key", async ({
  page,
}) => {
  const apiKey = "synthetic-browser-unsaved-api-key";
  const replacement = "synthetic-browser-replacement-key";
  const keys = [apiKey, replacement];
  const responses = [];
  // Inspect the actual response before browser navigation can evict Chromium's
  // response-body handle. Fetch once, preserve redirects and fulfill unchanged.
  await page.route(environment.APP_URL + "/**", async (route) => {
    if (
      !["document", "fetch", "xhr"].includes(route.request().resourceType())
    ) {
      await route.continue();
      return;
    }
    const response = await route.fetch({ maxRedirects: 0 });
    responses.push({
      text: JSON.stringify(response.headers()) + "\n" + (await response.text()),
    });
    await route.fulfill({ response });
  });
  const initial = supplierState(keys);
  await page.goto(environment.APP_URL + "/admin/login");
  await page.locator('[name="email"]').fill("supplier-browser@example.test");
  await page.locator('[name="password"]').fill("synthetic-browser-password");
  await page
    .getByRole("button", { name: "Masuk Dashboard", exact: true })
    .click();
  await page.waitForURL(environment.APP_URL + "/admin");
  await page.goto(environment.APP_URL + "/admin?tab=suppliers");
  await page.getByText("Tambah supplier", { exact: true }).click();
  const form = page.locator('form[action$="/admin/suppliers"]').first();
  await form.locator('[name="api_key"]').fill(apiKey);
  await form.getByLabel("Pilih supplier").selectOption("akunding");
  await expect(form.locator('[name="name"]')).toHaveValue("Akunding");
  await expect(form).toContainText("Mata uang otomatis: USDT");
  await form.getByLabel("Pilih supplier").selectOption("mwapi");
  await expect(form.locator('[name="name"]')).toHaveValue("MWAPI Reseller");
  await expect(form).toContainText("Mata uang otomatis: USDT");
  await form.getByLabel("Pilih supplier").selectOption("prodseller");
  await expect(form).toContainText("Kurs global");
  await form
    .getByRole("button", { name: "Buat supplier", exact: true })
    .click();
  const dialog = page.getByRole("dialog", {
    name: "Konfirmasi password",
    exact: true,
  });
  await expect(dialog).toBeVisible();
  await expect(form.locator('[name="api_key"]')).toHaveValue(apiKey);
  await dialog
    .getByLabel("Password admin", { exact: true })
    .fill("incorrect-synthetic-password");
  await dialog.getByRole("button", { name: "Konfirmasi dan simpan" }).click();
  await expect(dialog.getByRole("alert")).toContainText("Password");
  await expect(form.locator('[name="api_key"]')).toHaveValue(apiKey);
  expect(supplierState(keys).suppliers).toEqual(initial.suppliers);
  await expectNoSecretLeak(page, keys, responses);
  await dialog.getByRole("button", { name: "Batal", exact: true }).click();
  await expect(dialog).not.toBeVisible();
  await expect(form.locator('[name="api_key"]')).toHaveValue(apiKey);
  await expect(form).toContainText("Rp16.000");
  expect(supplierState(keys).suppliers).toEqual(initial.suppliers);
  await expectNoSecretLeak(page, keys, responses);
  await form
    .getByRole("button", { name: "Buat supplier", exact: true })
    .click();
  await expect(dialog).toBeVisible();
  await dialog
    .getByLabel("Password admin", { exact: true })
    .fill("synthetic-browser-password");
  await dialog.getByRole("button", { name: "Konfirmasi dan simpan" }).click();
  await page.waitForURL(environment.APP_URL + "/admin?tab=suppliers");
  await expect(
    page.getByText(
      "Supplier dibuat. Sinkronkan sebelum mengaktifkan pemetaan.",
      { exact: true }
    )
  ).toBeVisible();
  await expect(page.locator("body")).not.toContainText(apiKey);
  const createdState = supplierState(keys);
  expect(createdState.suppliers).toHaveLength(initial.suppliers.length + 1);
  const created = createdState.suppliers.filter(
    (supplier) =>
      !initial.suppliers.some((existing) => existing.id === supplier.id)
  );
  expect(created).toHaveLength(1);
  expect(created[0]).toMatchObject({
    provider: "prodseller",
    key_matches: [true, false],
    key_encrypted: true,
  });
  expect(
    createdState.suppliers.filter((supplier) => supplier.id !== created[0].id)
  ).toEqual(initial.suppliers);
  await expectNoSecretLeak(page, keys, responses);

  // A fresh session must also preserve an edited key when confirmation is needed.
  await page.context().clearCookies();
  await page.goto(environment.APP_URL + "/admin/login");
  await page.locator('[name="email"]').fill("supplier-browser@example.test");
  await page.locator('[name="password"]').fill("synthetic-browser-password");
  await page
    .getByRole("button", { name: "Masuk Dashboard", exact: true })
    .click();
  await page.waitForURL(environment.APP_URL + "/admin");
  await page.goto(environment.APP_URL + "/admin?tab=suppliers");
  const connection = page.locator("article").filter({
    has: page.locator(`form[action$="/admin/suppliers/${created[0].id}"]`),
  });
  await connection
    .locator("summary")
    .filter({ hasText: "Edit koneksi" })
    .click();
  const editForm = connection
    .locator("form")
    .filter({ has: page.locator('[name="api_key"]') });
  await editForm.locator('[name="api_key"]').fill(replacement);
  await editForm
    .getByRole("button", { name: "Simpan supplier", exact: true })
    .click();
  const editDialog = connection.getByRole("dialog", {
    name: "Konfirmasi password",
    exact: true,
  });
  await expect(editDialog).toBeVisible();
  await expect(editForm.locator('[name="api_key"]')).toHaveValue(replacement);
  await editDialog
    .getByLabel("Password admin", { exact: true })
    .fill("synthetic-browser-password");
  await editDialog
    .getByRole("button", { name: "Konfirmasi dan simpan" })
    .click();
  await page.waitForURL(environment.APP_URL + "/admin?tab=suppliers");
  await expect(
    page.getByText("Supplier diperbarui. Sinkronisasi ulang diperlukan.", {
      exact: true,
    })
  ).toBeVisible();
  const editedState = supplierState(keys);
  expect(editedState.suppliers).toHaveLength(createdState.suppliers.length);
  expect(
    editedState.suppliers.find((supplier) => supplier.id === created[0].id)
  ).toMatchObject({
    provider: "prodseller",
    key_matches: [false, true],
    key_encrypted: true,
  });
  expect(
    editedState.suppliers.filter((supplier) => supplier.id !== created[0].id)
  ).toEqual(initial.suppliers);
  await expectNoSecretLeak(page, keys, responses);
  await expect(page.locator("body")).not.toContainText(replacement);

  // The linked supplier workflow pages stay reachable from the connection card.
  await page
    .locator("article")
    .filter({
      has: page.locator(`form[action$="/admin/suppliers/${created[0].id}"]`),
    })
    .getByRole("link", { name: /Katalog privat/ })
    .click();
  await expect(page).toHaveURL(
    new RegExp(`/admin/suppliers/${created[0].id}/catalog$`)
  );
  await expect(
    page
      .getByRole("banner", { name: "Konteks halaman" })
      .getByRole("heading", { name: /^Katalog privat/ })
  ).toBeVisible();
  await expect(
    page.getByText("Provider", { exact: true }).first()
  ).toBeVisible();
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= window.innerWidth
    )
  ).toBe(true);
  expect(await page.locator("body").innerText()).not.toContain(replacement);
});

test("supplier margins can be edited and reviewed inline on mobile", async ({
  page,
}) => {
  run([path.join(directory, "fixtures/supplier-connection.php"), "margins"]);
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(environment.APP_URL + "/admin/login");
  await page.locator('[name="email"]').fill("supplier-browser@example.test");
  await page.locator('[name="password"]').fill("synthetic-browser-password");
  await page.getByRole("button", { name: "Masuk Dashboard" }).click();
  await page.waitForURL(environment.APP_URL + "/admin");
  await page.goto(environment.APP_URL + "/admin?tab=suppliers");
  await page
    .getByRole("link", { name: "Margin Supplier", exact: true })
    .last()
    .click();
  await expect(
    page.getByRole("heading", { name: "Margin Supplier" })
  ).toBeVisible();
  const first = page.getByRole("article", { name: "Margin Browser B" });
  const second = page.getByRole("article", { name: "Margin Browser C" });
  await expect(page.getByText("Harga otomatis", { exact: true })).toBeVisible();
  const familyFilter = page.getByLabel("Family", { exact: true });
  const applyFilter = page.getByRole("button", { name: "Terapkan filter" });
  await familyFilter.selectOption({ label: "Family Browser" });
  await applyFilter.click();
  await expect(first).toBeVisible();
  await expect(second).toHaveCount(0);
  const productFilter = page.getByLabel("Produk", { exact: true });
  await productFilter.selectOption({ label: "Margin Browser B" });
  await applyFilter.click();
  await expect(first).toBeVisible();
  await expect(first.getByText("Rp18.201", { exact: true })).toBeVisible();
  await expect(first.getByText("1.5 USDT", { exact: true })).toBeVisible();
  await expect(first.getByRole("listitem")).toHaveText([
    /Supplier Ekonomis.*Modal terendah.*Rp16\.901.*≈ 1\.056313 USDT/s,
    /Supplier Margin Browser.*Supplier acuan.*Rp18\.201/s,
    /Supplier Cadangan.*Rp18\.851/s,
  ]);
  await expect(first).toHaveCount(1);
  await expect(
    page.getByRole("article", { name: "Margin Browser A" })
  ).toHaveCount(0);
  await familyFilter.selectOption("");
  await productFilter.selectOption("");
  await applyFilter.click();
  await expect(second).toBeVisible();
  const theme = page.locator("[data-theme-toggle]:visible");
  await theme.focus();
  await theme.press("Enter");
  await expect(page.locator("html")).toHaveAttribute("data-theme", "dark");
  for (const width of [320, 768, 1280]) {
    await page.setViewportSize({ width, height: 844 });
    await first
      .getByText("Supplier Ekonomis", { exact: true })
      .scrollIntoViewIfNeeded();
    expect(
      await page.evaluate(
        () => document.documentElement.scrollWidth <= innerWidth
      )
    ).toBe(true);
  }
  await page.setViewportSize({ width: 390, height: 844 });
  await first.getByRole("button", { name: "Pakai saran" }).click();
  await expect(first.getByRole("textbox")).toHaveValue("20500");
  await expect(
    first.getByText("Selisih pada supplier acuan: +Rp2.299")
  ).toBeVisible();
  await second.getByRole("textbox").fill("22000");
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth <= innerWidth
    )
  ).toBe(true);
  await page.getByRole("button", { name: "Tinjau & Simpan" }).click();
  await expect(
    page.getByRole("heading", { name: "Tinjau 2 perubahan harga" })
  ).toBeVisible();
  await page.getByRole("button", { name: "Konfirmasi & Simpan" }).click();
  await expect(
    page.getByText("2 harga jual IDR berhasil disimpan.")
  ).toBeVisible();
  await expect(first.getByText("Rp20.500", { exact: true })).toBeVisible();
  await expect(second.getByText("Rp22.000", { exact: true })).toBeVisible();
});

test("Owner can finish an unlimited invoice with manual accounts after a validation error", async ({
  page,
}) => {
  const { path: reviewPath, invoice } = JSON.parse(
    run([
      path.join(directory, "fixtures/supplier-connection.php"),
      "unlimited-review",
    ])
  );
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(environment.APP_URL + "/admin/login");
  await page.locator('[name="email"]').fill("supplier-browser@example.test");
  await page.locator('[name="password"]').fill("synthetic-browser-password");
  await page.getByRole("button", { name: "Masuk Dashboard" }).click();
  await page.waitForURL(environment.APP_URL + "/admin");
  await page.goto(environment.APP_URL + reviewPath);
  await expect(page.getByRole("heading", { name: invoice })).toBeVisible();
  const accounts = page.getByRole("textbox", { name: /Data 1 akun/ });
  const save = page.getByRole("button", {
    name: "Simpan akun dan lanjutkan pengiriman",
  });
  await accounts.fill("synthetic-extra-1\nsynthetic-extra-2");
  await save.click();
  await expect(page.getByText("jumlah akun harus 1 unit.")).toBeVisible();
  await expect(accounts).toHaveValue("");
  await accounts.fill("synthetic-customer-account");
  await save.click();
  await expect(
    page.getByText("Akun lokal disimpan.", { exact: false })
  ).toBeVisible();
  await expect(page.getByText("akun siap", { exact: true })).toBeVisible();
  await expect(save).toHaveCount(0);
  await expect(page.locator("body")).not.toContainText(
    "synthetic-customer-account"
  );
});

test("Owner can reconcile a known MWAPI debit without delivering accounts", async ({
  page,
}) => {
  test.setTimeout(35_000);
  const fixture = path.join(directory, "fixtures/supplier-connection.php");
  const { path: purchasePath, purchase } = JSON.parse(
    run([fixture, "mwapi-debit"])
  );
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(environment.APP_URL + "/admin/login");
  await page.locator('[name="email"]').fill("supplier-browser@example.test");
  await page.locator('[name="password"]').fill("synthetic-browser-password");
  await page.getByRole("button", { name: "Masuk Dashboard" }).click();
  await page.waitForURL(environment.APP_URL + "/admin");
  await page.goto(environment.APP_URL + "/admin/confirm-password");
  await page
    .getByLabel("Password", { exact: true })
    .fill("synthetic-browser-password");
  await page.getByRole("button", { name: "Konfirmasi", exact: true }).click();
  await page.waitForURL(environment.APP_URL + "/admin");
  await page.goto(environment.APP_URL + purchasePath);
  await page
    .getByText("Pemeriksaan lanjutan supplier", { exact: true })
    .click();
  const action = page.locator('select[name="action"]');
  await expect(action.locator('option[value="recover"]')).toHaveCount(0);
  await action.selectOption("debit_confirmed");
  await expect(page.getByLabel("ID supplier order terverifikasi")).toHaveValue(
    "5012"
  );
  await page.getByLabel("Jumlah pada bukti debit").fill("1");
  await page
    .getByLabel("Biaya aktual pada bukti debit", { exact: false })
    .fill("1000000");
  await page
    .getByLabel("Referensi kasus dukungan MWAPI", { exact: false })
    .fill("MW-CASE-543");
  await page
    .getByLabel("Catatan verifikasi / bukti")
    .fill("Dukungan mengonfirmasi debit order 5012 untuk invoice ini.");
  await page
    .getByRole("button", { name: "Jalankan tindakan fulfillment" })
    .click();
  await expect(
    page.getByText("Tindakan supplier diproses.", { exact: false })
  ).toBeVisible();
  expect(
    JSON.parse(run([fixture, "mwapi-debit-state", String(purchase)]))
  ).toEqual({
    hold: 0,
    cost: 1_000_000,
    order: "processing",
  });
});

function supplierState(keys) {
  return JSON.parse(
    run(
      [path.join(directory, "fixtures/supplier-connection.php"), "state"],
      JSON.stringify({ keys })
    )
  );
}

async function expectNoSecretLeak(page, keys, responses) {
  for (const response of await Promise.all(responses)) {
    for (const key of keys) expect(response.text.includes(key)).toBe(false);
  }
  const storage = await page.evaluate(() =>
    JSON.stringify({
      local: Object.entries(localStorage),
      session: Object.entries(sessionStorage),
    })
  );
  const cookies = JSON.stringify(await page.context().cookies());
  for (const key of keys) {
    expect(storage.includes(key)).toBe(false);
    expect(cookies.includes(key)).toBe(false);
  }
  const state = supplierState(keys);
  expect(state.sessions_checked).toBeGreaterThan(0);
  expect(state.sessions_contain_key).toBe(false);
  for (const supplier of state.suppliers)
    expect(supplier.key_encrypted).toBe(true);
}

function run(args, input) {
  const result = spawnSync("php", args, {
    cwd: appDir,
    env: environment,
    encoding: "utf8",
    input,
  });
  if (result.status !== 0) throw new Error(result.stderr || result.stdout);
  return result.stdout.trim();
}
