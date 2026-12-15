function toBuffer(value) {
  return Uint8Array.from(
    atob(value.replaceAll("-", "+").replaceAll("_", "/")),
    (char) => char.charCodeAt(0)
  );
}

function toBase64Url(buffer) {
  const bytes = new Uint8Array(buffer);
  let binary = "";
  for (const byte of bytes) binary += String.fromCharCode(byte);
  return btoa(binary)
    .replaceAll("+", "-")
    .replaceAll("/", "_")
    .replace(/=+$/, "");
}

function credentialOptions(options, create) {
  const parse = create
    ? window.PublicKeyCredential.parseCreationOptionsFromJSON
    : window.PublicKeyCredential.parseRequestOptionsFromJSON;
  if (parse) return parse.call(window.PublicKeyCredential, options);

  options.challenge = toBuffer(options.challenge);
  if (create) options.user.id = toBuffer(options.user.id);
  for (const entry of (create
    ? options.excludeCredentials
    : options.allowCredentials) ?? []) {
    entry.id = toBuffer(entry.id);
  }
  return options;
}

async function post(url, csrf, body) {
  const response = await fetch(url, {
    method: "POST",
    credentials: "same-origin",
    redirect: "error",
    cache: "no-store",
    headers: {
      Accept: "application/json",
      "Content-Type": "application/json",
      "X-CSRF-TOKEN": csrf,
    },
    body: JSON.stringify(body),
  });
  if (response.status === 429)
    throw new Error(
      "Terlalu banyak percobaan. Tunggu satu menit, lalu coba lagi."
    );
  if (response.status === 419)
    throw new Error(
      "Sesi halaman kedaluwarsa. Muat ulang halaman dan coba lagi."
    );
  const result = response.headers
    .get("content-type")
    ?.includes("application/json")
    ? await response.json()
    : null;
  if (!response.ok || !result) {
    throw new Error(
      result?.message ??
        "Permintaan passkey tidak dapat diproses. Muat ulang halaman dan coba lagi."
    );
  }
  return result;
}

function responseError(error, create) {
  if (error?.name === "NotAllowedError" || error?.name === "AbortError") {
    return create
      ? "Pendaftaran passkey batal atau kedaluwarsa. Masukkan kembali password Owner untuk mencoba lagi."
      : "Konfirmasi passkey batal atau kedaluwarsa. Coba konfirmasi lagi.";
  }
  if (error?.name === "InvalidStateError" && create) {
    return "Pengelola yang dipilih sudah menyimpan passkey ini. Pilih pengelola lain atau gunakan ponsel.";
  }
  if (error instanceof DOMException || error instanceof TypeError) {
    return "Passkey tidak dapat digunakan. Periksa perangkat dan sambungan Anda, lalu coba lagi.";
  }
  return error.message;
}

function init(form, create) {
  const status = form.parentElement.querySelector(
    "[data-owner-passkey-status]"
  );
  if (
    !window.isSecureContext ||
    !window.PublicKeyCredential ||
    !navigator.credentials
  ) {
    status.textContent =
      "Passkey tidak tersedia di browser ini. Buka dashboard di browser yang mendukung passkey.";
    return;
  }

  form.addEventListener("submit", async (event) => {
    event.preventDefault();
    const button = form.querySelector('button[type="submit"]');
    if (button.disabled) return;

    button.disabled = true;
    status.textContent = "Menyiapkan permintaan passkey…";
    let navigating = false;
    try {
      const fields = form.elements;
      const csrf = fields.namedItem("_token").value;
      const preview = create
        ? null
        : {
            fingerprint: fields.namedItem("fingerprint").value,
            version: fields.namedItem("version").value,
          };
      const pending = post(
        form.dataset.optionsUrl,
        csrf,
        create
          ? {
              label: fields.namedItem("label").value,
              password: fields.namedItem("password").value,
            }
          : preview
      );
      if (create) fields.namedItem("password").value = "";

      const options = await pending;
      const publicKey = credentialOptions(options.publicKey, create);
      status.textContent = "Selesaikan verifikasi di jendela passkey browser.";
      const credential = create
        ? await navigator.credentials.create({ publicKey })
        : await navigator.credentials.get({ publicKey });
      if (!credential || credential.type !== "public-key") {
        throw new DOMException("No passkey returned", "NotAllowedError");
      }

      const response = credential.response;
      const identity = {
        id: toBase64Url(credential.rawId),
        clientDataJSON: toBase64Url(response.clientDataJSON),
      };
      const body = create
        ? {
            ...identity,
            attestationObject: toBase64Url(response.attestationObject),
          }
        : {
            ...preview,
            passkey: {
              ...identity,
              authenticatorData: toBase64Url(response.authenticatorData),
              signature: toBase64Url(response.signature),
              ...(response.userHandle
                ? { userHandle: toBase64Url(response.userHandle) }
                : {}),
            },
          };

      status.textContent = "Memverifikasi passkey…";
      const result = await post(form.action, csrf, body);
      window.location.assign(result.redirect);
      navigating = true;
    } catch (error) {
      status.textContent = responseError(error, create);
    } finally {
      if (!navigating) button.disabled = false;
    }
  });
  form.hidden = false;
}

for (const form of document.querySelectorAll(
  "[data-owner-passkey-enrollment], [data-owner-passkey-confirmation]"
)) {
  init(form, form.hasAttribute("data-owner-passkey-enrollment"));
}
