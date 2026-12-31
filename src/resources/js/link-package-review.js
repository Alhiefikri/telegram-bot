export default () => ({
  busy: false,
  confirmation: "",
  feedback: {},
  message: "",
  revision: 0,

  invalidate() {
    this.revision += 1;
    this.confirmation = "";
    this.feedback = {};
    this.message = "";
  },

  async submit(event) {
    if (this.busy) return;
    const form = event.currentTarget;
    const operation = event.submitter?.value ?? "preview";
    const data = new FormData(form);
    data.set("operation", operation);
    if (operation === "confirm") {
      if (!this.confirmation) return;
      data.set("confirmation", this.confirmation);
    }
    this.invalidate();
    const revision = this.revision;
    this.busy = true;
    try {
      const response = await fetch(form.action, {
        method: "POST",
        body: data,
        headers: { Accept: "application/json" },
        cache: "no-store",
      });
      const result = await response.json();
      if (result.redirect && response.ok) {
        form.reset();
        window.location.assign(result.redirect);
        return;
      }
      if (revision !== this.revision) return;
      const locations = new Set(
        [...form.querySelectorAll("[data-location]")].map(
          (element) => element.dataset.location
        )
      );
      const messages = [];
      for (const [field, devices] of Object.entries(result.units ?? {})) {
        this.feedback[field] = `Perangkat: ${devices.join(", ")}`;
      }
      for (const [field, problems] of Object.entries(result.errors ?? {})) {
        if (locations.has(field)) this.feedback[field] = problems.join(" ");
        else messages.push(...problems);
      }
      this.confirmation = response.ok ? (result.confirmation ?? "") : "";
      this.message = this.confirmation
        ? "Semua unit siap dikonfirmasi. Belum ada data yang disimpan."
        : messages.join(" ") ||
          (result.errors
            ? "Periksa unit yang ditandai."
            : "Permintaan gagal. Muat ulang invoice sebelum mencoba kembali.");
    } catch {
      this.message =
        "Permintaan gagal. Muat ulang invoice sebelum mencoba kembali.";
    } finally {
      this.busy = false;
    }
  },
});
