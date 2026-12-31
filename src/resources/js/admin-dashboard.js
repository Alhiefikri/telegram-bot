import accountInputWorkflow, {
  emptyAccountInputState,
} from "./admin-dashboard/account-input-workflow.js";
import dashboardNavigation from "./admin-dashboard/navigation.js";
import modalFocus from "./admin-dashboard/modal-focus.js";
import familyOrdering from "./admin-dashboard/family-ordering.js";

const COPY_RESET_DELAY_MS = 1600;
const EMPTY_IMAGE_FILE_NAME = "Tidak ada file yang dipilih";
const RETURN_TARGET_HIGHLIGHT_MS = 1800;
const ACCOUNT_INPUT_SWITCH_CONFIRMATION =
  "Beralih ke Input Cepat? Draf akun yang belum disimpan tetap berada di halaman sampai modal ditutup.";

let productQuantityPriceTierSequence = 0;

const newProductQuantityPriceTier = () => ({
  _key: `product-tier-${++productQuantityPriceTierSequence}`,
  minimumQuantity: "",
  priceAmount: "",
  usdtPriceAmount: "",
});

const normalizeProductQuantityPriceTiers = (tiers) =>
  Array.isArray(tiers)
    ? tiers.map((tier) => ({
        _key:
          tier?._key ?? `product-tier-${++productQuantityPriceTierSequence}`,
        minimumQuantity: tier?.minimumQuantity ?? tier?.minimum_quantity ?? "",
        priceAmount: tier?.priceAmount ?? tier?.price_amount ?? "",
        usdtPriceAmount: tier?.usdtPriceAmount ?? tier?.usdt_price_amount ?? "",
      }))
    : [];

const emptyProductForm = () => ({
  productModalMode: "create",
  productFormMethod: "",
  productId: null,
  productName: "",
  productIcon: "",
  productTelegramPlanButtonLabel: "",
  productPrice: "",
  productUsdtPrice: "",
  productResellerPrice: "",
  productResellerUsdtPrice: "",
  productCategoryId: "",
  productFamilyId: "",
  productDescription: "",
  productDescriptionMs: "",
  productDescriptionEn: "",
  productContentLocale: "id",
  productWarrantyPolicy: "",
  productWarrantyPolicyMs: "",
  productWarrantyPolicyEn: "",
  productDeliveryNote: "",
  productUsageGuideTitle: "",
  productUsageGuideUrl: "",
  productIsActive: true,
  productUniqueCredentialEmail: false,
  productManualUnlimited: false,
  productManualStock: false,
  productDeliveryFormat: "account",
  productLinkPackageOrigins: "",
  productLinkPackageApiEnabled: false,
  productLinkPackageStoreBotEnabled: false,
  productManualStockQuantity: "",
  productManualStockExpected: "",
  productImageFileName: EMPTY_IMAGE_FILE_NAME,
  productImageUrl: "",
  telegramProductImageUrl: "",
  telegramProductImageFileName: EMPTY_IMAGE_FILE_NAME,
  telegramChannelImageUrl: "",
  telegramChannelImageFileName: EMPTY_IMAGE_FILE_NAME,
  productQuantityPriceTiers: [],
  productQuantityPriceTierErrors: {},
});

const emptyCategoryForm = () => ({
  categoryFormMode: "create",
  categoryFormMethod: "",
  categoryId: null,
  categoryName: "",
  categoryDescription: "",
  categoryIsActive: true,
  categorySortOrder: 0,
});

const emptyProductFamilyForm = () => ({
  familyFormMode: "create",
  familyFormMethod: "",
  familyId: null,
  familySlug: "",
  familyName: "",
  familyIcon: "",
  familyDescription: "",
  familySortOrder: 0,
  familyImageFileName: EMPTY_IMAGE_FILE_NAME,
  familyImageUrl: "",
  familySidebarIconUrl: "",
  familySidebarIconFileName: EMPTY_IMAGE_FILE_NAME,
  telegramFamilyImageUrl: "",
  telegramFamilyImageFileName: EMPTY_IMAGE_FILE_NAME,
});

const STOCK_GROUPS = [
  {
    key: "ready",
    label: "READY / TERSEDIA",
    helper:
      "Akun belum dipakai. Ini prioritas paling atas untuk diedit, dihapus, atau dikirim.",
    statuses: ["TERSEDIA"],
    color: "#38bdf8",
  },
  {
    key: "reserved",
    label: "DIPESAN",
    helper:
      "Sedang ditahan oleh order aktif/pending. Bisa dilepas lewat tombol batal order.",
    statuses: ["DIPESAN"],
    color: "#facc15",
  },
  {
    key: "repair",
    label: "PERLU REPAIR",
    helper:
      "Order expired/cancelled masih menempel ke stok. Lepas dulu sebelum dipakai lagi.",
    statuses: ["EXPIRED", "CANCELLED", "REPAIR"],
    color: "#fb7185",
  },
  {
    key: "other",
    label: "STATUS LAIN",
    helper: "Riwayat status selain ready, dipesan, repair, dan paid.",
    statuses: [],
    color: "#c4b5fd",
  },
  {
    key: "paid",
    label: "PAID",
    helper:
      "Riwayat 30 hari terakhir berdasarkan waktu pembayaran. Maksimal 25 akun per halaman.",
    statuses: ["PAID"],
    color: "#7BD10A",
  },
];

const stockGroupFor = (status) =>
  STOCK_GROUPS.find((group) => group.statuses.includes(status)) ??
  STOCK_GROUPS.find((group) => group.key === "other");

const stockGroupRank = (status) =>
  STOCK_GROUPS.findIndex((group) => group.key === stockGroupFor(status).key);

const editableStockItems = (items = []) =>
  [...items]
    .sort(
      (first, second) =>
        stockGroupRank(first.status) - stockGroupRank(second.status) ||
        (first.status === "PAID" ? 0 : Number(first.id) - Number(second.id))
    )
    .map((item, index) => ({
      ...item,
      editing: false,
      copying: false,
      copyMessage: "",
      displayIndex: index + 1,
      groupKey: stockGroupFor(item.status).key,
    }));

const newOperationKey = () => {
  if (globalThis.crypto?.randomUUID) {
    return globalThis.crypto.randomUUID();
  }

  if (globalThis.crypto?.getRandomValues) {
    const bytes = new Uint8Array(16);
    globalThis.crypto.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes].map((value) => value.toString(16).padStart(2, "0"));
    return `${hex.slice(0, 4).join("")}-${hex.slice(4, 6).join("")}-${hex
      .slice(6, 8)
      .join("")}-${hex.slice(8, 10).join("")}-${hex.slice(10).join("")}`;
  }

  return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, (char) => {
    const random = Math.floor(Math.random() * 16);
    const value = char === "x" ? random : (random & 0x3) | 0x8;
    return value.toString(16);
  });
};

export function salesFilter() {
  return {
    salesFilter: "all",
    isSalesFilterActive(key) {
      return this.salesFilter === key;
    },
    orderVisible(element) {
      return (
        this.salesFilter === "all" ||
        element.dataset.orderFilterGroups.split(" ").includes(this.salesFilter)
      );
    },
  };
}

// Half of the unmeasured tooltip width: the widest (`w-52`) variant. It only
// applies to the first reveal, before the element can be measured.
const SALES_CHART_TOOLTIP_HALF_PX = 104;

export function salesChart(points = []) {
  return {
    points: Array.isArray(points) ? points : [],
    activeIndex: null,
    tooltipLeft: "0px",
    show(index) {
      this.activeIndex = Number.isInteger(index) ? index : null;
      // The tooltip is hidden until now, so position it once it has a width.
      const apply = () => {
        this.tooltipLeft = this.positionFor(index);
      };
      if (typeof this.$nextTick === "function") {
        this.$nextTick(apply);

        return;
      }
      apply();
    },
    hide() {
      this.activeIndex = null;
    },
    activePoint() {
      return this.activeIndex === null
        ? null
        : (this.points[this.activeIndex] ?? null);
    },
    /**
     * Center the tooltip on its bucket while keeping it inside the plot so the
     * first and last buckets stay readable at every viewport width, including
     * the narrower tooltip the phone layout renders.
     */
    positionFor(index) {
      const plot = this.$refs?.plot;
      const width = plot?.clientWidth ?? 0;
      if (!width || !this.points.length) {
        return "0px";
      }

      const measured = this.$refs?.tooltip?.offsetWidth ?? 0;
      const half = Math.min(
        measured > 0 ? measured / 2 : SALES_CHART_TOOLTIP_HALF_PX,
        width / 2
      );
      const center = ((index + 0.5) / this.points.length) * width;

      return `${Math.round(Math.min(Math.max(center, half), Math.max(width - half, half)))}px`;
    },
  };
}

export default function adminDashboard(initialState = {}) {
  return {
    ...modalFocus,
    ...dashboardNavigation(),
    ...familyOrdering(initialState),
    get familyOrderDirty() {
      return this.isFamilyOrderDirty();
    },
    get familyMoveTargets() {
      return this.familyOrderMoveTargets();
    },
    activeTab: initialState.activeTab ?? "stats",
    copied: false,
    storeLink: initialState.storeLink ?? "",
    copyState: "Salin",
    categoryModalOpen: Boolean(initialState.categoryModalOpen),
    categoryFormSubmitting: false,
    categoryFormAction: initialState.categoryCreateUrl ?? "",
    categoryCreateUrl: initialState.categoryCreateUrl ?? "",
    ...emptyCategoryForm(),
    ...(initialState.categoryForm ?? {}),
    productModalOpen: Boolean(initialState.productModalOpen),
    productFormSubmitting: false,
    productFormAction: initialState.productStoreUrl ?? "",
    ...emptyProductForm(),
    ...(initialState.productForm ?? {}),
    productQuantityPriceTiers: normalizeProductQuantityPriceTiers(
      initialState.productForm?.productQuantityPriceTiers ?? []
    ),
    productQuantityPriceTierErrors:
      initialState.productForm?.productQuantityPriceTierErrors ?? {},
    productDeliveryNoteOpen: Boolean(
      initialState.productForm?.productDeliveryNoteOpen
    ),
    categoryModalOpener: null,
    familyModalOpen: Boolean(initialState.familyModalOpen),
    familyFormSubmitting: false,
    familyFormAction: initialState.familyCreateUrl ?? "",
    familyCreateUrl: initialState.familyCreateUrl ?? "",
    ...emptyProductFamilyForm(),
    ...(initialState.familyForm ?? {}),
    stockModalOpen: Boolean(initialState.stockModalOpen),
    stockFormAction: initialState.stockForm?.stockFormAction ?? "",
    stockAccountsFormAction:
      initialState.stockForm?.stockAccountsFormAction ?? "",
    stockAccountsReviewAction:
      initialState.stockForm?.stockAccountsReviewAction ?? "",
    stockReturnUrl: initialState.stockForm?.stockReturnUrl ?? "",
    stockProductId: initialState.stockForm?.stockProductId ?? null,
    stockProductName: initialState.stockForm?.stockProductName ?? "",
    stockProductStock: initialState.stockForm?.stockProductStock ?? 0,
    familyModalOpener: null,
    stockProductDeliveryNote:
      initialState.stockForm?.stockProductDeliveryNote ?? "",
    stockItems: initialState.stockForm?.stockItems ?? "",
    stockOperationKey: initialState.stockForm?.stockOperationKey ?? "",
    stockInputFormat: initialState.stockForm?.stockFormat ?? "legacy",
    structuredStockInputEnabled: Boolean(
      initialState.structuredStockInputEnabled
    ),
    stockFormSubmitting: false,
    stockInputMode: "quick",
    ...accountInputWorkflow({ createOperationKey: newOperationKey }),
    manageStockModalOpen: Boolean(initialState.manageStockModalOpen),
    manageStockProductName: "",
    manageStockProductStock: 0,
    manageStockItems: [],
    manageStockAvailableCount: 0,
    manageStockSupplierCapacity: 0,
    manageStockSupplierCapacityReasons: [],
    manageStockSummary: { available: 0, reserved: 0, paid: 0 },
    manageStockTruncated: false,
    manageStockPaidPagination: { previousUrl: null, nextUrl: null },
    manageStockPaidLoading: false,
    manageStockPaidError: "",
    manageStockPaidRequestId: 0,
    manageStockAddPayload: null,
    manageStockLoading: false,
    manageStockLoadError: "",
    manageStockLoadPayload: null,
    manageStockLoadEditingItemId: null,
    manageStockRequestId: 0,
    stockCountSnapshots: {},
    manageStockSelectedIds: [],
    manageStockBulkDeleteUrl: "",
    manageStockDeleting: false,
    manageStockDeleteMessage: "",
    manageStockDeleteError: "",
    manageStockInitialPayload: initialState.manageStockPayload ?? null,
    manageStockInitialEditingItemId:
      initialState.manageStockEditingItemId ?? null,
    manageStockErrors: initialState.manageStockErrors ?? {},
    productModalOpener: null,
    stockModalOpener: null,
    manageStockModalOpener: null,
    paymentSwitchOpen: false,
    paymentSwitchForm: null,
    paymentSwitchOpener: null,
    paymentSwitchCurrentLabel: "",
    checkoutMaintenanceOpen: false,
    checkoutMaintenanceForm: null,
    checkoutMaintenanceOpener: null,
    checkoutMaintenanceConfirmationText: "",
    customerApiAvailabilityOpen: false,
    customerApiAvailabilityForm: null,
    customerApiAvailabilityOpener: null,
    customerApiAvailabilityConfirmationText: "",
    paymentSwitchTargetLabel: "",

    init() {
      this.initNavigation();
      this.$nextTick(() => {
        if (this.productModalOpen) {
          this.focusProductModalField();
          return;
        }

        if (this.stockModalOpen) {
          if (!this.stockOperationKey) {
            this.stockOperationKey = newOperationKey();
          }

          if (this.stockInputMode === "account") {
            this.$nextTick(() =>
              document.getElementById("account-email-0")?.focus()
            );
          } else {
            this.$refs.stockItems?.focus();
          }
          return;
        }

        if (this.manageStockModalOpen && this.manageStockInitialPayload) {
          const payload = this.manageStockInitialPayload;
          const editingItemId = this.manageStockInitialEditingItemId;
          this.manageStockInitialPayload = null;
          this.manageStockLoadPayload = payload;
          this.manageStockLoadEditingItemId = editingItemId;
          this.loadManageStockPayload(payload, editingItemId).then(() => {
            if (!this.manageStockLoadError && this.manageStockModalOpen) {
              this.focusManageStockError();
            }
          });
          return;
        }

        if (this.categoryModalOpen) {
          this.$refs.categoryName?.focus();
          return;
        }

        if (this.familyModalOpen) {
          this.$refs.familyName?.focus();
          return;
        }

        this.focusReturnTarget();
      });
    },
    destroy() {
      this.manageStockRequestId += 1;
      this.manageStockPaidRequestId += 1;
      this.manageStockPaidLoading = false;
      this.manageStockPaidPagination = { previousUrl: null, nextUrl: null };
      this.manageStockItems = [];
      this.destroyNavigation();
    },

    openPaymentProviderSwitch(event) {
      const form = event.currentTarget;
      this.paymentSwitchForm = form;
      this.paymentSwitchOpener = document.activeElement;
      this.paymentSwitchCurrentLabel =
        form.dataset.providerSwitchFrom ?? "Provider aktif";
      this.paymentSwitchTargetLabel =
        form.dataset.providerSwitchTarget ?? "Provider baru";
      this.paymentSwitchOpen = true;
      this.$nextTick(() => this.$refs.paymentSwitchConfirm?.focus());
    },

    closePaymentProviderSwitch(restoreFocus = true) {
      const opener = this.paymentSwitchOpener;
      this.paymentSwitchOpen = false;
      this.paymentSwitchForm = null;
      this.paymentSwitchOpener = null;
      this.paymentSwitchCurrentLabel = "";
      this.paymentSwitchTargetLabel = "";

      if (restoreFocus) {
        this.restoreModalFocus(opener);
      }
    },

    submitPaymentProviderSwitch() {
      const form = this.paymentSwitchForm;
      if (!form) {
        return;
      }

      this.paymentSwitchOpen = false;
      this.paymentSwitchForm = null;
      this.paymentSwitchOpener = null;
      HTMLFormElement.prototype.submit.call(form);
    },

    openCheckoutMaintenanceConfirmation(event) {
      const form = event.currentTarget;
      const target = form.dataset.checkoutMaintenanceTarget;
      const active = form.querySelector('input[name="active"]')?.value === "1";

      this.checkoutMaintenanceForm = form;
      this.checkoutMaintenanceOpener = document.activeElement;
      this.checkoutMaintenanceConfirmationText =
        target === "activate"
          ? "Aktifkan Checkout Maintenance dan tahan pembuatan Order baru?"
          : target === "deactivate"
            ? "Nonaktifkan Checkout Maintenance dan buka checkout baru?"
            : active
              ? "Simpan perubahan catatan Checkout Maintenance?"
              : "Aktifkan Checkout Maintenance dan tahan pembuatan Order baru?";
      this.checkoutMaintenanceOpen = true;
      this.$nextTick(() => this.$refs.checkoutMaintenanceConfirm?.focus());
    },

    closeCheckoutMaintenanceConfirmation(restoreFocus = true) {
      const opener = this.checkoutMaintenanceOpener;
      this.checkoutMaintenanceOpen = false;
      this.checkoutMaintenanceForm = null;
      this.checkoutMaintenanceOpener = null;
      this.checkoutMaintenanceConfirmationText = "";

      if (restoreFocus) {
        this.restoreModalFocus(opener);
      }
    },

    submitCheckoutMaintenanceConfirmation() {
      const form = this.checkoutMaintenanceForm;
      if (!form) {
        return;
      }

      const confirmed = form.querySelector('input[name="confirmed"]');
      if (confirmed) {
        confirmed.value = "1";
      }

      this.checkoutMaintenanceOpen = false;
      this.checkoutMaintenanceForm = null;
      this.checkoutMaintenanceOpener = null;
      HTMLFormElement.prototype.submit.call(form);
    },

    openCustomerApiAvailabilityConfirmation(event) {
      const form = event.currentTarget;
      const enabled =
        form.querySelector('input[name="enabled"]')?.value === "1";

      this.customerApiAvailabilityForm = form;
      this.customerApiAvailabilityOpener = document.activeElement;
      this.customerApiAvailabilityConfirmationText = enabled
        ? "Aktifkan Customer API dan buka pemesanan berbasis saldo untuk key yang ada?"
        : "Matikan Customer API dan tolak semua panggilan /api/v1 dengan 503 api_maintenance?";
      this.customerApiAvailabilityOpen = true;
      this.$nextTick(() => this.$refs.customerApiAvailabilityConfirm?.focus());
    },

    closeCustomerApiAvailabilityConfirmation(restoreFocus = true) {
      const opener = this.customerApiAvailabilityOpener;
      this.customerApiAvailabilityOpen = false;
      this.customerApiAvailabilityForm = null;
      this.customerApiAvailabilityOpener = null;
      this.customerApiAvailabilityConfirmationText = "";

      if (restoreFocus) {
        this.restoreModalFocus(opener);
      }
    },

    submitCustomerApiAvailabilityConfirmation() {
      const form = this.customerApiAvailabilityForm;
      if (!form) {
        return;
      }

      const confirmed = form.querySelector('input[name="confirmed"]');
      if (confirmed) {
        confirmed.value = "1";
      }

      this.customerApiAvailabilityOpen = false;
      this.customerApiAvailabilityForm = null;
      this.customerApiAvailabilityOpener = null;
      HTMLFormElement.prototype.submit.call(form);
    },

    goToTab(tab, openProductForm = false) {
      this.closeSidebar(false);
      const url = new URL(window.location.href);
      url.searchParams.set("tab", tab);

      if (openProductForm) {
        url.searchParams.set("product_form", "create");
      } else {
        url.searchParams.delete("product_form");
      }

      window.location.assign(url);
    },

    focusReturnTarget() {
      let targetId = "";

      try {
        targetId = decodeURIComponent(window.location.hash.replace(/^#/, ""));
      } catch (error) {
        targetId = "";
      }

      if (!targetId) {
        return;
      }

      const fallbackId = targetId.startsWith("sales-proof-")
        ? "admin-section-sales"
        : null;
      const target =
        document.getElementById(targetId) ??
        (fallbackId ? document.getElementById(fallbackId) : null);
      if (!target?.matches("[data-admin-return-target]")) {
        return;
      }

      const reduceMotion = window.matchMedia(
        "(prefers-reduced-motion: reduce)"
      ).matches;
      target.scrollIntoView({ block: "start", behavior: "auto" });
      target.focus({ preventScroll: true });
      target.classList.add("admin-return-target-highlight");

      window.setTimeout(
        () => target.classList.remove("admin-return-target-highlight"),
        reduceMotion ? 900 : RETURN_TARGET_HIGHLIGHT_MS
      );
    },
    setProductContentLocale(locale) {
      if (!["id", "ms", "en"].includes(locale)) {
        return;
      }

      this.productContentLocale = locale;
    },

    handleProductContentTabKeydown(event) {
      const key = event.key;
      if (!["ArrowRight", "ArrowLeft", "Home", "End"].includes(key)) {
        return;
      }

      const list = event.currentTarget.closest('[role="tablist"]');
      const tabs = list
        ? Array.from(list.querySelectorAll('[role="tab"]'))
        : [];
      const currentIndex = tabs.indexOf(event.currentTarget);
      if (currentIndex < 0 || tabs.length === 0) {
        return;
      }

      const nextIndex =
        key === "Home"
          ? 0
          : key === "End"
            ? tabs.length - 1
            : (currentIndex + (key === "ArrowRight" ? 1 : -1) + tabs.length) %
              tabs.length;
      const nextTab = tabs[nextIndex];

      this.setProductContentLocale(nextTab.dataset.productContentLocale);
      this.$nextTick(() => nextTab.focus());
    },

    setStockInputMode(mode) {
      if (this.accountInputSubmitting) {
        return false;
      }
      if (mode !== "quick" && mode !== "account") {
        return false;
      }

      if (mode === this.stockInputMode) {
        return true;
      }

      if (
        this.stockInputMode === "account" &&
        mode === "quick" &&
        this.accountInputDirty() &&
        !window.confirm(ACCOUNT_INPUT_SWITCH_CONFIRMATION)
      ) {
        return false;
      }

      this.stockInputMode = mode;
      this.accountInputMessage = "";

      if (mode === "account" && !this.accountInputOperationKey) {
        this.accountInputOperationKey = newOperationKey();
      }

      this.$nextTick(() => {
        if (mode === "account") {
          document.getElementById("account-email-0")?.focus();
        } else {
          this.$refs.stockItems?.focus();
        }
      });

      return true;
    },

    handleStockInputTabKeydown(event) {
      const key = event.key;
      if (!["ArrowRight", "ArrowLeft", "Home", "End"].includes(key)) {
        return;
      }

      const tabs = Array.from(
        document.querySelectorAll('#stock-modal [role="tab"]')
      );
      const currentIndex = tabs.indexOf(event.currentTarget);
      if (currentIndex < 0 || tabs.length === 0) {
        return;
      }

      const nextIndex =
        key === "Home"
          ? 0
          : key === "End"
            ? tabs.length - 1
            : (currentIndex + (key === "ArrowRight" ? 1 : -1) + tabs.length) %
              tabs.length;
      const nextTab = tabs[nextIndex];

      event.preventDefault();
      if (this.setStockInputMode(nextTab.dataset.stockInputMode)) {
        this.$nextTick(() => nextTab.focus());
      }
    },

    stockItemCount() {
      return this.stockItems
        .split(/\r?\n/)
        .map((row) => row.trim())
        .filter(Boolean).length;
    },

    manageStockGroups() {
      return STOCK_GROUPS.map((group) => ({
        ...group,
        items: this.manageStockItems.filter(
          (item) => item.groupKey === group.key
        ),
      })).filter((group) => group.items.length > 0 || group.key === "paid");
    },

    stockCredentialText(item) {
      if (item.credential_format !== "structured_account") {
        return item.secret ?? "";
      }
      const payload = item.credential_payload;
      if (!payload) return "";
      const lines = [
        `Email: ${payload.email}`,
        `Password: ${payload.password}`,
      ];
      if (payload.access_method === "otp_mail_link") {
        lines.push(`OTP Mail Link: ${payload.access_value}`);
      } else if (payload.access_method === "auth_token") {
        lines.push(`Auth Token: ${payload.access_value}`);
      }
      if (payload.reader_mail_link) {
        lines.push(`Reader Mail Link: ${payload.reader_mail_link}`);
      }
      if (payload.tutorial_override) {
        lines.push(`Tutorial: ${payload.tutorial_override}`);
      }
      return lines.join("\n");
    },

    async copyStockCredential(item, article) {
      const text = this.stockCredentialText(item);
      if (!text || item.copying) return;
      const requestId = this.manageStockRequestId;
      item.copying = true;
      item.copyMessage = "";
      try {
        if (!navigator.clipboard?.writeText) {
          throw new Error("clipboard_unavailable");
        }
        await navigator.clipboard.writeText(text);
        if (
          this.manageStockModalOpen &&
          requestId === this.manageStockRequestId
        ) {
          item.copyMessage = "Kredensial tersalin.";
        }
      } catch {
        if (
          !this.manageStockModalOpen ||
          requestId !== this.manageStockRequestId ||
          !article.isConnected
        )
          return;
        const field =
          article.querySelector("textarea.stock-credential") ??
          article.querySelector(".stock-credential");
        field.focus();
        if (field instanceof HTMLTextAreaElement) {
          field.select();
        } else {
          const range = document.createRange();
          range.selectNodeContents(field);
          const selection = window.getSelection();
          selection.removeAllRanges();
          selection.addRange(range);
        }
        item.copyMessage =
          "Salin otomatis tidak tersedia. Teks dipilih; salin lewat menu browser atau Ctrl+C / Cmd+C.";
      } finally {
        item.copying = false;
      }
    },

    manageStockError(field) {
      const value = this.manageStockErrors?.[field];

      if (Array.isArray(value)) {
        return value[0] ?? "";
      }

      return typeof value === "string" ? value : "";
    },

    manageStockErrorMessages() {
      return Object.values(this.manageStockErrors ?? {})
        .flatMap((value) => (Array.isArray(value) ? value : [value]))
        .filter((value) => typeof value === "string" && value !== "");
    },

    focusManageStockError() {
      const itemId = this.manageStockInitialEditingItemId;
      if (itemId === null || itemId === undefined) {
        return;
      }

      this.$nextTick(() => {
        document
          .getElementById("stock-item-editor-" + itemId)
          ?.querySelector('input:not([type="hidden"]), select, textarea')
          ?.focus();
      });
    },

    restoreModalFocus(opener) {
      this.$nextTick(() => {
        if (opener?.isConnected) {
          opener.focus();
        }
      });
    },
    productQuantityPriceTierError(index, field) {
      const messages =
        this.productQuantityPriceTierErrors?.[
          `quantity_price_tiers.${index}.${field}`
        ];

      return Array.isArray(messages) ? (messages[0] ?? "") : (messages ?? "");
    },

    productQuantityPriceTierScheduleError() {
      const messages =
        this.productQuantityPriceTierErrors?.quantity_price_tiers;

      return Array.isArray(messages) ? (messages[0] ?? "") : (messages ?? "");
    },

    addProductQuantityPriceTier() {
      if (this.productQuantityPriceTiers.length >= 5) {
        return;
      }

      this.productQuantityPriceTiers.push(newProductQuantityPriceTier());
    },

    removeProductQuantityPriceTier(index) {
      this.productQuantityPriceTiers.splice(index, 1);
    },

    focusProductModalField() {
      this.$nextTick(() => {
        const dialog = document.getElementById("product-modal");
        const invalidField = dialog?.querySelector(
          '[aria-invalid="true"]:not([type="hidden"])'
        );

        (invalidField ?? this.$refs.productName)?.focus();
      });
    },

    resetImageInput(ref, fileNameField) {
      const input = this.$refs[ref];
      if (input) {
        input.value = "";
      }
      this[fileNameField] = EMPTY_IMAGE_FILE_NAME;
    },

    updateTelegramProductImageFileName(event) {
      this.telegramProductImageFileName =
        event?.target?.files?.[0]?.name ?? EMPTY_IMAGE_FILE_NAME;
    },

    openProductForm(familyId = null) {
      this.productModalOpener = document.activeElement;
      Object.assign(this, {
        activeTab: "produk",
        productFormAction: initialState.productStoreUrl ?? "",
        productFormSubmitting: false,
        ...emptyProductForm(),
        productModalOpen: true,
      });
      if (familyId !== null && familyId !== undefined) {
        this.productFamilyId = String(familyId);
      }
      this.resetImageInput("productImage", "productImageFileName");
      this.resetImageInput(
        "telegramProductImage",
        "telegramProductImageFileName"
      );
      this.resetImageInput(
        "telegramChannelImage",
        "telegramChannelImageFileName"
      );
      this.$nextTick(() => this.$refs.productName?.focus());
    },
    addProductToFamily(familyId) {
      // The family group shortcut opens the create form with that family
      // preselected; membership is written by the product create request.
      this.openProductForm(familyId);
    },

    openCategoryManagement() {
      this.categoryModalOpener = document.activeElement;
      Object.assign(this, {
        activeTab: "produk",
        categoryModalOpen: true,
        categoryFormSubmitting: false,
        categoryFormAction: this.categoryCreateUrl,
        ...emptyCategoryForm(),
      });
      this.$nextTick(() => this.$refs.categoryName?.focus());
    },

    openCategoryEditModal(category) {
      Object.assign(this, {
        activeTab: "produk",
        categoryModalOpen: true,
        categoryFormSubmitting: false,
        categoryFormMode: "edit",
        categoryFormAction: category.updateUrl,
        categoryFormMethod: "PATCH",
        categoryId: category.id,
        categoryName: category.name,
        categoryDescription: category.description ?? "",
        categoryIsActive: Boolean(category.isActive),
        categorySortOrder: category.sortOrder ?? 0,
      });
      this.$nextTick(() => this.$refs.categoryName?.focus());
    },

    resetCategoryForm() {
      Object.assign(this, {
        categoryFormSubmitting: false,
        categoryFormAction: this.categoryCreateUrl,
        ...emptyCategoryForm(),
      });
      this.$nextTick(() => this.$refs.categoryName?.focus());
    },

    closeCategoryManagement() {
      const opener = this.categoryModalOpener;
      this.categoryFormSubmitting = false;
      this.categoryModalOpen = false;
      this.categoryModalOpener = null;
      this.restoreModalFocus(opener);
    },

    submitCategoryForm(event) {
      if (!event.target.checkValidity()) {
        return;
      }

      this.categoryFormSubmitting = true;
      this.categoryModalOpen = false;
    },

    openProductFamilyForm() {
      if (this.familyOrderSaving) return;
      this.familyModalOpener = document.activeElement;
      Object.assign(this, {
        activeTab: "produk",
        familyModalOpen: true,
        familyFormSubmitting: false,
        familyFormAction: this.familyCreateUrl,
        ...emptyProductFamilyForm(),
      });
      this.$nextTick(() => this.$refs.familyOrderTitle?.focus());
      this.resetImageInput("familyImage", "familyImageFileName");
      this.resetImageInput("familySidebarIcon", "familySidebarIconFileName");
      this.resetImageInput(
        "telegramFamilyImage",
        "telegramFamilyImageFileName"
      );
    },

    openProductFamilyEditModal(family) {
      if (
        this.familyOrderSaving ||
        (this.familyOrderDirty &&
          !confirm("Batalkan draf urutan sebelum mengedit family?"))
      )
        return;
      if (this.familyOrderDirty) this.resetFamilyOrder();
      if (!this.familyModalOpen) {
        this.familyModalOpener = document.activeElement;
      }
      Object.assign(this, {
        activeTab: "produk",
        familyModalOpen: true,
        familyFormSubmitting: false,
        familyFormMode: "edit",
        familyFormAction: family.updateUrl,
        familyFormMethod: "PATCH",
        familyId: family.id,
        familySlug: family.slug ?? "",
        familyName: family.name,
        familyIcon: family.icon ?? "",
        familyDescription: family.description ?? "",
        familySortOrder:
          this.familyOrderSaved.find((item) => item.id === family.id)
            ?.sort_order ??
          family.sortOrder ??
          0,
        familyImageUrl: family.imageUrl ?? "",
        familySidebarIconUrl: family.sidebarIconUrl ?? "",
        telegramFamilyImageUrl: family.telegramImageUrl ?? "",
      });
      this.$nextTick(() => this.$refs.familyName?.focus());
      this.resetImageInput("familyImage", "familyImageFileName");
      this.resetImageInput("familySidebarIcon", "familySidebarIconFileName");
      this.resetImageInput(
        "telegramFamilyImage",
        "telegramFamilyImageFileName"
      );
    },

    resetProductFamilyForm() {
      Object.assign(this, {
        familyFormSubmitting: false,
        familyFormAction: this.familyCreateUrl,
        ...emptyProductFamilyForm(),
      });
      this.resetImageInput("familyImage", "familyImageFileName");
      this.resetImageInput("familySidebarIcon", "familySidebarIconFileName");
      this.resetImageInput(
        "telegramFamilyImage",
        "telegramFamilyImageFileName"
      );
      this.$nextTick(() => this.$refs.familyName?.focus());
    },

    closeProductFamilyModal() {
      if (this.familyOrderSaving) return;
      if (
        this.familyOrderDirty &&
        !confirm("Tutup tanpa menyimpan perubahan urutan?")
      )
        return;
      if (this.familyOrderDirty) this.resetFamilyOrder();
      const opener = this.familyModalOpener;
      this.familyFormSubmitting = false;
      this.familyModalOpen = false;
      this.familyModalOpener = null;
      this.restoreModalFocus(opener);
    },

    submitProductFamilyForm(event) {
      if (this.familyOrderSaving || this.familyOrderDirty) {
        event.preventDefault();
        return;
      }
      if (!event.target.checkValidity()) {
        return;
      }

      this.familyFormSubmitting = true;
      this.familyModalOpen = false;
    },

    openProductEditModal(product) {
      this.productModalOpener = document.activeElement;
      Object.assign(this, {
        activeTab: "produk",
        productModalMode: "edit",
        productFormAction: product.updateUrl,
        productFormSubmitting: false,
        productFormMethod: "PATCH",
        productId: product.id,
        productName: product.name,
        productIcon: product.icon ?? "",
        productTelegramPlanButtonLabel:
          product.telegram_plan_button_label ?? "",
        productPrice: product.priceAmount,
        productUsdtPrice: product.usdtPriceAmount ?? "",
        productResellerPrice: product.resellerPriceAmount ?? "",
        productResellerUsdtPrice: product.resellerUsdtPriceAmount ?? "",
        productQuantityPriceTiers: normalizeProductQuantityPriceTiers(
          product.quantityPriceTiers ?? []
        ),
        productQuantityPriceTierErrors: {},
        productCategoryId: product.categoryId ?? "",
        productDescription: product.description,
        productDescriptionMs: product.descriptionMs ?? "",
        productDescriptionEn: product.descriptionEn ?? "",
        productContentLocale: "id",
        productWarrantyPolicy: product.warrantyPolicy ?? "",
        productWarrantyPolicyMs: product.warrantyPolicyMs ?? "",
        productWarrantyPolicyEn: product.warrantyPolicyEn ?? "",
        productDeliveryNote: product.deliveryNote ?? "",
        productUsageGuideTitle: product.usageGuideTitle ?? "",
        productUsageGuideUrl: product.usageGuideUrl ?? "",
        productIsActive: product.isActive,
        productUniqueCredentialEmail: product.uniqueCredentialEmail ?? false,
        productManualUnlimited: product.manualUnlimited ?? false,
        productManualStock: product.manualStock ?? false,
        productDeliveryFormat: product.deliveryFormat ?? "account",
        productLinkPackageOrigins: product.linkPackageOrigins ?? "",
        productLinkPackageApiEnabled: Boolean(product.linkPackageApiEnabled),
        productLinkPackageStoreBotEnabled: Boolean(
          product.linkPackageStoreBotEnabled
        ),
        productManualStockQuantity: "",
        productManualStockExpected: product.stock,
        productImageUrl: product.imageUrl ?? "",
        telegramProductImageUrl: product.telegramImageUrl ?? "",
        telegramChannelImageUrl: product.telegramChannelImageUrl ?? "",
        productDeliveryNoteOpen:
          String(product.deliveryNote || "").trim().length > 0,
        productModalOpen: true,
      });
      this.resetImageInput("productImage", "productImageFileName");
      this.resetImageInput(
        "telegramProductImage",
        "telegramProductImageFileName"
      );
      this.resetImageInput(
        "telegramChannelImage",
        "telegramChannelImageFileName"
      );
      this.$nextTick(() => this.$refs.productName?.focus());
    },

    closeProductModal() {
      const opener = this.productModalOpener;
      this.productFormSubmitting = false;
      this.productModalOpen = false;
      this.productModalOpener = null;
      this.restoreModalFocus(opener);
    },

    submitProductForm(event) {
      if (!event.target.checkValidity()) {
        return;
      }

      this.productFormSubmitting = true;
      this.productModalOpen = false;
    },

    manageStockSelectableItems() {
      return this.manageStockItems.filter(
        (item) => item.editable && item.delete_url
      );
    },

    toggleManageStockSelection(id) {
      if (this.manageStockDeleting) return;
      this.manageStockSelectedIds = this.manageStockSelectedIds.includes(id)
        ? this.manageStockSelectedIds.filter((selected) => selected !== id)
        : [...this.manageStockSelectedIds, id];
    },

    toggleAllManageStockSelection() {
      if (this.manageStockDeleting) return;
      const ids = this.manageStockSelectableItems().map((item) => item.id);
      this.manageStockSelectedIds = ids.every((id) =>
        this.manageStockSelectedIds.includes(id)
      )
        ? []
        : ids;
    },

    async deleteSelectedManageStock() {
      const ids = [...this.manageStockSelectedIds];
      if (
        this.manageStockDeleting ||
        this.manageStockLoading ||
        !ids.length ||
        !this.manageStockBulkDeleteUrl
      )
        return;
      if (
        !confirm(
          `Hapus ${ids.length} akun stok terpilih? Tindakan ini permanen dan tidak dapat dibatalkan.`
        )
      )
        return;

      this.manageStockDeleting = true;
      this.manageStockDeleteMessage = "";
      this.manageStockDeleteError = "";
      try {
        const response = await fetch(this.manageStockBulkDeleteUrl, {
          method: "DELETE",
          credentials: "same-origin",
          headers: {
            Accept: "application/json",
            "Content-Type": "application/json",
            "X-CSRF-TOKEN":
              document.querySelector('meta[name="csrf-token"]')?.content ?? "",
          },
          body: JSON.stringify({ stock_item_ids: ids }),
        });
        const body = await response.json().catch(() => ({}));
        if (
          !response.ok ||
          response.redirected ||
          body.deleted_count !== ids.length
        ) {
          this.manageStockDeleteError =
            response.status === 422
              ? "Pilihan stok berubah atau tidak dapat dihapus. Tidak ada stok dihapus. Pilih kembali setelah data dimuat ulang."
              : "Penghapusan belum dapat dipastikan. Periksa data terbaru sebelum mencoba lagi.";
        } else {
          this.manageStockDeleteMessage = `${ids.length} akun stok berhasil dihapus.`;
        }
      } catch {
        this.manageStockDeleteError =
          "Koneksi terputus. Periksa data terbaru sebelum mencoba lagi.";
      } finally {
        this.manageStockSelectedIds = [];
        await this.retryManageStockLoad();
        this.manageStockDeleting = false;
      }
    },

    applyManageStockPayload(product, editingItemId = null) {
      const editingId = editingItemId === null ? null : String(editingItemId);
      if (
        Number.isInteger(product.availableStock) &&
        Number.isInteger(product.reservedStock)
      ) {
        this.stockCountSnapshots[product.id] = {
          stock: product.stock,
          available: product.availableStock,
          reserved: product.reservedStock,
        };
      }

      Object.assign(this, {
        manageStockBulkDeleteUrl: product.bulkDeleteUrl ?? "",
        manageStockSelectedIds: [],
        manageStockProductName: product.name,
        manageStockProductStock: product.stock,
        manageStockItems: editableStockItems(product.stockItems).map(
          (item) => ({
            ...item,
            editing: editingId !== null && String(item.id) === editingId,
          })
        ),
        manageStockAvailableCount: product.availableStockItemCount || 0,
        manageStockSupplierCapacity: product.supplierAvailableCapacity || 0,
        manageStockSupplierCapacityReasons: Array.isArray(
          product.supplierCapacityReasons
        )
          ? product.supplierCapacityReasons
          : [],
        manageStockSummary: product.stockSummary || {
          available: product.availableStockItemCount || 0,
          reserved: 0,
          paid: 0,
        },
        manageStockTruncated: Boolean(product.stockItemsTruncated),
        manageStockPaidPagination: product.paidPagination ?? {
          previousUrl: null,
          nextUrl: null,
        },
        manageStockLoadError: "",
        manageStockAddPayload: {
          id: product.id,
          name: product.name,
          stock: product.stock,
          stockUrl: product.stockUrl,
          stockAccountsUrl: product.stockAccountsUrl,
          stockReturnUrl: product.stockReturnUrl,
          deliveryNote: product.deliveryNote,
        },
      });
    },

    async loadManageStockPayload(product, editingItemId = null) {
      const requestId = ++this.manageStockRequestId;
      this.manageStockLoadPayload = product;
      this.manageStockLoadEditingItemId = editingItemId;
      this.manageStockLoadError = "";
      this.manageStockLoading = true;
      this.manageStockPaidRequestId += 1;
      this.manageStockPaidLoading = false;
      this.manageStockPaidError = "";
      this.manageStockPaidPagination = { previousUrl: null, nextUrl: null };
      this.manageStockSelectedIds = [];
      this.manageStockItems = [];
      this.manageStockSummary = { available: 0, reserved: 0, paid: 0 };
      this.manageStockSupplierCapacity = 0;
      this.manageStockSupplierCapacityReasons = [];
      this.manageStockTruncated = false;

      try {
        const response = await fetch(product?.stockItemsUrl ?? "", {
          credentials: "same-origin",
          headers: { Accept: "application/json" },
        });
        const body = await response.json().catch(() => ({}));

        if (!response.ok) {
          throw new Error(
            body.message ?? "Data stok produk tidak dapat dimuat."
          );
        }

        if (!Array.isArray(body.stockItems) || !body.stockSummary) {
          throw new Error("Respons data stok produk tidak valid.");
        }

        if (requestId === this.manageStockRequestId) {
          this.applyManageStockPayload({ ...product, ...body }, editingItemId);
        }
      } catch (error) {
        if (requestId === this.manageStockRequestId) {
          this.manageStockLoadError =
            error instanceof Error
              ? error.message
              : "Data stok produk tidak dapat dimuat.";
        }
      } finally {
        if (requestId === this.manageStockRequestId) {
          this.manageStockLoading = false;
        }
      }
    },

    async retryManageStockLoad() {
      if (!this.manageStockLoadPayload) {
        return;
      }

      await this.loadManageStockPayload(
        this.manageStockLoadPayload,
        this.manageStockLoadEditingItemId
      );
    },
    async loadManageStockPaidPage(url) {
      if (!url || this.manageStockPaidLoading || this.manageStockLoading)
        return;
      const requestId = ++this.manageStockPaidRequestId;
      this.manageStockPaidLoading = true;
      this.manageStockPaidError = "";
      try {
        const response = await fetch(url, {
          credentials: "same-origin",
          headers: { Accept: "application/json" },
        });
        const body = await response.json().catch(() => ({}));
        if (
          !response.ok ||
          !Array.isArray(body.stockItems) ||
          !body.paidPagination
        ) {
          throw new Error(body.message ?? "Riwayat PAID tidak dapat dimuat.");
        }
        if (requestId !== this.manageStockPaidRequestId) return;
        this.manageStockItems = [
          ...this.manageStockItems.filter((item) => item.groupKey !== "paid"),
          ...editableStockItems(body.stockItems),
        ];
        this.manageStockPaidPagination = body.paidPagination;
      } catch (error) {
        if (requestId === this.manageStockPaidRequestId) {
          this.manageStockPaidError =
            error instanceof Error
              ? error.message
              : "Riwayat PAID tidak dapat dimuat.";
        }
      } finally {
        if (requestId === this.manageStockPaidRequestId) {
          this.manageStockPaidLoading = false;
        }
      }
    },

    async openManageStockModal(product) {
      if (this.manageStockDeleting) return;
      this.manageStockDeleteMessage = "";
      this.manageStockDeleteError = "";
      this.manageStockModalOpener = document.activeElement;
      this.manageStockInitialPayload = null;
      this.manageStockInitialEditingItemId = null;
      this.manageStockErrors = {};
      Object.assign(this, {
        activeTab: "produk",
        manageStockModalOpen: true,
        manageStockProductName: product.name,
        manageStockProductStock: product.stock,
      });
      await this.loadManageStockPayload(product);
      if (!this.manageStockModalOpen) {
        return;
      }

      this.$nextTick(() =>
        this.modalFocusableElements(
          document.getElementById("manage-stock-modal")
        )[0]?.focus()
      );
    },

    closeManageStockModal(restoreFocus = true) {
      if (this.manageStockDeleting) return;
      this.manageStockSelectedIds = [];
      this.manageStockBulkDeleteUrl = "";
      this.manageStockDeleteMessage = "";
      this.manageStockDeleteError = "";
      const opener = this.manageStockModalOpener;
      this.manageStockRequestId += 1;
      this.manageStockPaidRequestId += 1;
      this.manageStockPaidLoading = false;
      this.manageStockPaidError = "";
      this.manageStockPaidPagination = { previousUrl: null, nextUrl: null };
      this.manageStockModalOpen = false;
      this.manageStockLoading = false;
      this.manageStockLoadError = "";
      this.manageStockLoadPayload = null;
      this.manageStockLoadEditingItemId = null;
      this.manageStockItems = [];
      this.manageStockSummary = { available: 0, reserved: 0, paid: 0 };
      this.manageStockAddPayload = null;
      this.manageStockInitialPayload = null;
      this.manageStockInitialEditingItemId = null;
      this.manageStockErrors = {};
      this.manageStockModalOpener = null;

      if (restoreFocus) {
        this.restoreModalFocus(opener);
      }
    },

    openStockModalFromManage() {
      if (
        !this.manageStockAddPayload ||
        this.manageStockLoading ||
        this.manageStockDeleting
      ) {
        return;
      }

      const product = this.manageStockAddPayload;
      const opener = this.manageStockModalOpener;
      this.closeManageStockModal(false);
      this.openStockModal(product, opener);
    },

    openStockModal(product, opener = document.activeElement) {
      this.stockModalOpener = opener;
      const nextAccountInputDraftRevision = this.accountInputDraftRevision + 1;
      Object.assign(this, {
        activeTab: "produk",
        stockFormAction: product.stockUrl,
        stockAccountsFormAction: product.stockAccountsUrl ?? "",
        stockAccountsReviewAction: product.stockAccountsReviewUrl ?? "",
        stockReturnUrl: product.stockReturnUrl ?? "",
        stockProductId: product.id,
        stockProductName: product.name,
        stockProductStock: product.stock,
        stockProductDeliveryNote: product.deliveryNote ?? "",
        stockItems: "",
        stockOperationKey: newOperationKey(),
        stockInputFormat: "legacy",
        stockFormSubmitting: false,
        stockInputMode: "quick",
        ...emptyAccountInputState(newOperationKey),
        accountInputDraftRevision: nextAccountInputDraftRevision,
        stockModalOpen: true,
      });
      this.$nextTick(() => this.$refs.stockItems?.focus());
    },
    closeStockModal(force = false) {
      if (this.accountInputSubmitting && !force) {
        return;
      }
      if (!force && !this.confirmAccountInputClose()) {
        return;
      }

      const opener = this.stockModalOpener;
      const nextAccountInputDraftRevision = this.accountInputDraftRevision + 1;
      this.stockFormSubmitting = false;
      this.accountInputSubmitting = false;
      this.stockModalOpen = false;
      this.stockItems = "";
      this.stockOperationKey = "";
      this.stockInputFormat = "legacy";
      this.stockInputMode = "quick";
      Object.assign(this, {
        ...emptyAccountInputState(newOperationKey),
        accountInputDraftRevision: nextAccountInputDraftRevision,
      });
      this.stockModalOpener = null;
      this.restoreModalFocus(opener);
    },

    submitStockForm(event) {
      if (!event.target.checkValidity()) {
        return;
      }

      if (!this.confirmAccountInputClose()) {
        event.preventDefault();
        return;
      }

      if (!this.stockOperationKey) {
        this.stockOperationKey = newOperationKey();
      }

      this.stockFormSubmitting = true;
      this.stockModalOpen = false;
    },

    handleCloseModal(event) {
      if (event.detail?.modal === "stock-modal") {
        this.closeStockModal();
      }

      if (event.detail?.modal === "product-modal") {
        this.closeProductModal();
      }

      if (event.detail?.modal === "admin-category-management") {
        this.closeCategoryManagement();
      }

      if (event.detail?.modal === "admin-product-family-management") {
        this.closeProductFamilyModal();
      }

      if (event.detail?.modal === "manage-stock-modal") {
        this.closeManageStockModal();
      }
    },

    markStoreLinkCopied() {
      this.copied = true;
      this.copyState = "Tersalin";
      setTimeout(() => {
        this.copied = false;
        this.copyState = "Salin";
      }, COPY_RESET_DELAY_MS);
    },

    async copyText(text) {
      if (!navigator.clipboard?.writeText) {
        throw new Error("clipboard_unavailable");
      }

      await navigator.clipboard.writeText(text);
      this.markStoreLinkCopied();
    },

    async copyStoreLink() {
      try {
        await this.copyText(this.storeLink);
      } catch (error) {
        window.prompt("Salin link toko", this.storeLink);
      }
    },

    async copyProductShareLink(url) {
      try {
        await this.copyText(url);
      } catch (error) {
        window.prompt("Salin link produk", url);
      }
    },
  };
}
