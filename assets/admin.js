"use strict";

for (const pageSizeForm of document.querySelectorAll("form[data-auto-page-size]")) {
    const pageSize = pageSizeForm.querySelector('select[name="size"]');
    const apply = pageSizeForm.querySelector(".page-size-apply");
    if (!pageSize || !apply) {
        continue;
    }

    pageSize.addEventListener("change", () => {
        if (typeof pageSizeForm.requestSubmit === "function") {
            pageSizeForm.requestSubmit(apply);
        } else {
            apply.click();
        }
    });
    apply.hidden = true;
}

for (const removalForm of document.querySelectorAll("form[data-confirm-photo-removal]")) {
    removalForm.addEventListener("submit", (event) => {
        const filename = removalForm.querySelector('input[name="photo_name"]')?.value.trim()
            || removalForm.dataset.confirmPhotoRemoval?.trim();
        const message = filename
            ? `Ջնջե՞լ «${filename}» լուսանկարը պահոցից։`
            : "Ջնջե՞լ այս լուսանկարը պահոցից։";
        if (!window.confirm(`${message}\nՋնջված ֆայլը վերականգնել հնարավոր չէ։`)) {
            event.preventDefault();
        }
    });
}

const bulkRemoval = document.querySelector("#orphan-photo-bulk");

if (bulkRemoval) {
    const selectPage = bulkRemoval.querySelector("[data-select-photo-page]");
    const selectedCount = bulkRemoval.querySelector("[data-selected-photo-count]");
    const removeSelected = bulkRemoval.querySelector('button[value="selected"]');
    const removeAll = bulkRemoval.querySelector('button[value="all"]');
    const confirmation = bulkRemoval.elements.namedItem("confirm_photo_removal");
    const total = Number(bulkRemoval.elements.namedItem("orphan_count").value);
    const rows = [...bulkRemoval.elements].filter((input) => input.name === "filenames[]");

    function countSelectedPhotos() {
        return rows.filter((photo) => photo.checked).length;
    }

    function reportPhotoSelection() {
        const count = countSelectedPhotos();
        selectPage.checked = count === rows.length;
        selectPage.indeterminate = count > 0 && count < rows.length;
        selectedCount.textContent = `Նշված՝ ${count}`;
        removeSelected.disabled = count === 0;
    }

    selectPage.addEventListener("change", () => {
        for (const photo of rows) {
            photo.checked = selectPage.checked;
        }
        reportPhotoSelection();
    });
    for (const photo of rows) {
        photo.addEventListener("change", reportPhotoSelection);
    }
    window.addEventListener("pageshow", reportPhotoSelection);

    bulkRemoval.addEventListener("submit", (event) => {
        confirmation.value = "";
        const allPages = event.submitter === removeAll;
        const count = allPages ? total : countSelectedPhotos();
        if (!count || (event.submitter !== removeSelected && !allPages)) {
            event.preventDefault();
            return;
        }
        const message = allPages
            ? `Ջնջե՞լ առանց քարտի բոլոր լուսանկարները (${count})՝ ցանկի բոլոր էջերից։`
            : `Ջնջե՞լ նշված լուսանկարները (${count})։`;
        if (window.confirm(`${message}\nՋնջված ֆայլերը վերականգնել հնարավոր չէ։`)) {
            confirmation.value = "1";
        } else {
            event.preventDefault();
        }
    });
    reportPhotoSelection();
    removeAll.disabled = total < 1;
    for (const cell of document.querySelectorAll("[data-photo-selection-column]")) {
        cell.hidden = false;
    }
    bulkRemoval.hidden = false;
}

const photoDialog = document.querySelector("#card-photo-dialog");

if (photoDialog && typeof photoDialog.showModal === "function") {
    const preview = photoDialog.querySelector("#card-photo-preview");
    const title = photoDialog.querySelector("#card-photo-title");
    const message = photoDialog.querySelector("#card-photo-message");
    const defaultTitle = title.textContent.trim();
    let photoTrigger;

    for (const link of document.querySelectorAll("[data-photo-preview]")) {
        link.addEventListener("click", (event) => {
            if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
                return;
            }

            event.preventDefault();
            photoTrigger = link;
            title.textContent = link.dataset.photoName || defaultTitle;
            preview.hidden = true;
            message.textContent = "Բացվում է լուսանկարը…";
            message.hidden = false;
            photoDialog.showModal();
            preview.src = link.href;
        });
    }

    preview.addEventListener("load", () => {
        if (photoDialog.open) {
            preview.hidden = false;
            message.hidden = true;
        }
    });

    preview.addEventListener("error", () => {
        if (photoDialog.open) {
            message.textContent = "Չհաջողվեց բացել լուսանկարը։";
        }
    });

    photoDialog.addEventListener("click", (event) => {
        if (event.target !== photoDialog) {
            return;
        }
        const bounds = photoDialog.getBoundingClientRect();
        if (event.clientX < bounds.left || event.clientX > bounds.right
            || event.clientY < bounds.top || event.clientY > bounds.bottom) {
            photoDialog.close();
        }
    });

    photoDialog.addEventListener("close", () => {
        preview.removeAttribute("src");
        photoTrigger?.focus({ preventScroll: true });
    });
}

const form = document.querySelector("#photo-form");

if (form && typeof window.fetch === "function" && typeof window.FormData === "function") {
    const photo = form.querySelector("#photo");
    const folder = form.querySelector("#photo-folder");
    const folderPicker = form.querySelector("#folder-picker");
    const progress = form.querySelector("#photo-progress");
    const meter = form.querySelector("#photo-meter");
    const status = form.querySelector("#photo-status");
    const errors = form.querySelector("#photo-errors");
    const refresh = form.querySelector("#photo-refresh");
    const button = form.querySelector("button[type=submit]");
    const filename = /^[0-9]+\.(?:jpe?g|png|webp)$/i;

    photo.multiple = true;
    photo.labels[0].textContent = "Լուսանկարներ";

    if ("webkitdirectory" in folder) {
        folderPicker.hidden = false;
        folder.addEventListener("change", () => {
            if (folder.files.length) {
                photo.value = "";
            }
            photo.required = folder.files.length === 0;
        });
    }

    photo.addEventListener("change", () => {
        if (photo.files.length) {
            folder.value = "";
            photo.required = true;
        }
    });

    function reportError(file, message) {
        const item = document.createElement("li");
        item.textContent = file.name + " — " + message;
        errors.append(item);
        errors.hidden = false;
    }

    async function uploadPhoto(file, csrf) {
        const payload = new FormData();
        payload.append("action", "photo");
        payload.append("csrf", csrf);
        payload.append("photo", file, file.name);

        const response = await fetch(form.getAttribute("action"), {
            body: payload,
            headers: { Accept: "application/json" },
            method: "POST",
            credentials: "same-origin",
        });

        if (response.redirected || response.status === 401 || response.status === 403) {
            return { expired: true };
        }

        let result;
        try {
            result = await response.json();
        } catch {
            return { ok: false };
        }
        return { ok: response.ok && result?.ok === true, message: result?.message };
    }

    form.addEventListener("submit", async (event) => {
        event.preventDefault();
        if (button.disabled) {
            return;
        }

        const files = Array.from(folder.files.length ? folder.files : photo.files);
        const csrf = form.elements.namedItem("csrf").value;
        const codes = new Set();
        const validFiles = [];
        let failed = 0;
        let uploaded = 0;
        let expired = false;

        errors.replaceChildren();
        errors.hidden = true;
        refresh.hidden = true;
        progress.hidden = false;
        button.disabled = true;
        photo.disabled = true;
        folder.disabled = true;
        meter.value = 0;

        for (const file of files) {
            if (!filename.test(file.name)) {
                failed++;
                reportError(file, "Անունը պետք է պարունակի միայն ԳԹԿ համարը և ֆայլի ընդլայնումը։");
                continue;
            }
            const code = file.name.slice(0, file.name.lastIndexOf("."));
            if (codes.has(code)) {
                failed++;
                reportError(file, "Նույն ԳԹԿ համարով ֆայլ արդեն ընտրված է։");
                continue;
            }
            codes.add(code);
            validFiles.push(file);
        }

        meter.max = Math.max(validFiles.length, 1);
        try {
            for (const [index, file] of validFiles.entries()) {
                status.textContent = `Վերբեռնում՝ ${index + 1} / ${validFiles.length}`;
                try {
                    const result = await uploadPhoto(file, csrf);
                    if (result.expired) {
                        expired = true;
                        break;
                    }
                    if (result.ok) {
                        uploaded++;
                    } else {
                        failed++;
                        reportError(file, result.message || "Չհաջողվեց վերբեռնել։");
                    }
                } catch {
                    failed++;
                    reportError(file, "Կապի սխալ։ Փորձեք կրկին։");
                }
                meter.value = index + 1;
            }

            if (expired) {
                status.textContent = `Վերբեռնվել է ${uploaded} լուսանկար։ Շարունակելու համար նորից մուտք գործեք։`;
            } else {
                status.textContent = failed
                    ? `Վերբեռնվել է ${uploaded} լուսանկար։ Չհաջողված՝ ${failed}։`
                    : `Վերբեռնվել է ${uploaded} լուսանկար։`;
                if (!failed) {
                    form.reset();
                    photo.required = true;
                }
            }
        } finally {
            refresh.hidden = uploaded === 0;
            button.disabled = false;
            photo.disabled = false;
            folder.disabled = false;
        }
    });
}
