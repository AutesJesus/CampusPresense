// Profile photo (sign-up and Profile, profile_photo_dialogs()): the guide to a proper photo shows before the file
// picker, then the adjuster lets the person drag and zoom the picture into the frame; the input then holds the
// cropped picture. Cancelling the adjuster clears the input and fires "photo-crop-cancel" on it.
(() => {
    // ---------- the photo guide first: what a proper photo looks like ----------
    const photoGuide = document.getElementById('photo-guide');
    const photoInput = document.getElementById('profile_picture');
    if (photoGuide && photoInput) {
        document.querySelectorAll('label[for="profile_picture"]').forEach((label) => label.addEventListener('click', (event) => {
            event.preventDefault();
            photoGuide.showModal();
        }));
        photoGuide.querySelector('[data-photo-guide-cancel]').addEventListener('click', () => photoGuide.close());
        photoGuide.querySelector('[data-photo-guide-choose]').addEventListener('click', () => { photoGuide.close(); photoInput.click(); });
        photoGuide.addEventListener('click', (event) => { if (event.target === photoGuide) photoGuide.close(); });
    }

    const dialog = document.getElementById('profile-image-crop');
    if (!dialog) return;

    const frame = dialog.querySelector('[data-crop-frame]');
    const image = frame.querySelector('img');
    const zoomControl = dialog.querySelector('[data-crop-zoom]');
    const title = dialog.querySelector('#image-crop-title');
    let activeInput = null;
    let sourceUrl = null;
    let scale = 1;
    let baseScale = 1;
    let offsetX = 0;
    let offsetY = 0;
    let dragPoint = null;
    let applyingCrop = false;

    function clampPosition() {
        const width = image.naturalWidth * scale;
        const height = image.naturalHeight * scale;
        offsetX = Math.min(0, Math.max(frame.clientWidth - width, offsetX));
        offsetY = Math.min(0, Math.max(frame.clientHeight - height, offsetY));
        image.style.width = `${width}px`;
        image.style.left = `${offsetX}px`;
        image.style.top = `${offsetY}px`;
    }

    function setZoom(value) {
        const centerSourceX = (frame.clientWidth / 2 - offsetX) / scale;
        const centerSourceY = (frame.clientHeight / 2 - offsetY) / scale;
        scale = baseScale * Number(value);
        offsetX = frame.clientWidth / 2 - centerSourceX * scale;
        offsetY = frame.clientHeight / 2 - centerSourceY * scale;
        clampPosition();
    }

    document.querySelectorAll('[data-crop-kind]').forEach((input) => {
        input.addEventListener('change', () => {
            if (applyingCrop) return;
            const file = input.files && input.files[0];
            if (!file) return;
            activeInput = input;
            title.textContent = input.dataset.cropKind === 'cover' ? 'Position your cover photo' : 'Position your profile photo';
            const hint = dialog.querySelector('[data-crop-hint]');
            if (hint) hint.textContent = input.dataset.cropKind === 'cover' ? 'Drag the image to choose what appears in the frame.' : 'Drag to centre your face in the circle, and zoom so your head and shoulders fit, like an ID photo.';
            frame.classList.toggle('is-cover-crop', input.dataset.cropKind === 'cover');
            zoomControl.value = '1';
            if (sourceUrl) URL.revokeObjectURL(sourceUrl);
            sourceUrl = URL.createObjectURL(file);
            image.onload = () => {
                dialog.showModal();
                requestAnimationFrame(() => {
                    baseScale = Math.max(frame.clientWidth / image.naturalWidth, frame.clientHeight / image.naturalHeight);
                    scale = baseScale;
                    offsetX = (frame.clientWidth - image.naturalWidth * scale) / 2;
                    offsetY = (frame.clientHeight - image.naturalHeight * scale) / 2;
                    clampPosition();
                });
            };
            image.src = sourceUrl;
        });
    });

    zoomControl.addEventListener('input', () => setZoom(zoomControl.value));
    frame.addEventListener('pointerdown', (event) => {
        dragPoint = { x: event.clientX, y: event.clientY, offsetX, offsetY };
        frame.setPointerCapture(event.pointerId);
    });
    frame.addEventListener('pointermove', (event) => {
        if (!dragPoint) return;
        offsetX = dragPoint.offsetX + event.clientX - dragPoint.x;
        offsetY = dragPoint.offsetY + event.clientY - dragPoint.y;
        clampPosition();
    });
    ['pointerup', 'pointercancel', 'lostpointercapture'].forEach((eventName) => frame.addEventListener(eventName, () => { dragPoint = null; }));

    const cancelCrop = () => { if (activeInput) { activeInput.value = ''; activeInput.dispatchEvent(new Event('photo-crop-cancel')); } };
    dialog.querySelector('[data-crop-cancel]').addEventListener('click', () => {
        cancelCrop();
        dialog.close();
    });
    dialog.querySelector('[data-crop-apply]').addEventListener('click', () => {
        if (!activeInput) return;
        const frameWidth = frame.clientWidth;
        const frameHeight = frame.clientHeight;
        const outputWidth = activeInput.dataset.cropKind === 'cover' ? 1600 : 640;
        const outputHeight = activeInput.dataset.cropKind === 'cover' ? Math.round(outputWidth * frameHeight / frameWidth) : 640;
        const canvas = document.createElement('canvas');
        canvas.width = outputWidth;
        canvas.height = outputHeight;
        const context = canvas.getContext('2d');
        const sourceX = Math.max(0, -offsetX / scale);
        const sourceY = Math.max(0, -offsetY / scale);
        const sourceWidth = frameWidth / scale;
        const sourceHeight = frameHeight / scale;
        context.drawImage(image, sourceX, sourceY, sourceWidth, sourceHeight, 0, 0, outputWidth, outputHeight);
        canvas.toBlob((blob) => {
            if (!blob) return;
            const cropFile = new File([blob], `${activeInput.dataset.cropKind}-photo.png`, { type: 'image/png' });
            const transfer = new DataTransfer();
            transfer.items.add(cropFile);
            activeInput.files = transfer.files;
            document.querySelectorAll(`[data-crop-preview="${activeInput.name}"]`).forEach((preview) => {
                let previewImage = preview.querySelector('img');
                if (!previewImage) {
                    preview.replaceChildren();
                    previewImage = document.createElement('img');
                    preview.appendChild(previewImage);
                }
                previewImage.src = URL.createObjectURL(blob);
                previewImage.alt = activeInput.dataset.cropKind === 'cover' ? 'Cover photo preview' : 'Profile photo preview';
            });
            applyingCrop = true;
            activeInput.dispatchEvent(new Event('change', { bubbles: true }));
            applyingCrop = false;
            dialog.close();
        }, 'image/png');
    });
    dialog.addEventListener('cancel', cancelCrop);
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) {
            cancelCrop();
            dialog.close();
        }
    });
})();
