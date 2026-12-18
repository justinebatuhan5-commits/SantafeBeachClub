(function () {
    const digits = document.querySelectorAll('.pin-digit');
    const fullPin = document.getElementById('fullPin');
    const pinForm = document.getElementById('pinForm');
    const msgContainer = document.getElementById('msgContainer');
    const authLoader = document.getElementById('authLoader');
    const verifyBtn = document.getElementById('verifyPinBtn');
    const toggleBtn = document.getElementById('togglePinVisibilityBtn');

    let pinPending = false;
    let isLockedOut = false;

    if (!pinForm || !fullPin || digits.length === 0) return;

    function updateFullPin() {
        let combined = '';
        digits.forEach(d => { combined += d.value; });
        fullPin.value = combined;
    }

    function showMessage(msg, isSuccess = false) {
        if (!msgContainer) return;
        const safe = (typeof Security !== 'undefined' && Security.escapeHTML)
            ? Security.escapeHTML(msg)
            : String(msg).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        msgContainer.innerHTML = `<div class="${isSuccess ? 'success-box' : 'error'}">${safe}</div>`;
    }

    function maybeAutoSubmitPin() {
        if (!isLockedOut && fullPin.value.length === 6 && !pinPending) {
            pinForm.requestSubmit();
        }
    }

    if (toggleBtn) {
        toggleBtn.addEventListener('click', () => {
            const isHidden = digits[0].type === 'password';
            digits.forEach(d => { d.type = isHidden ? 'text' : 'password'; });
            toggleBtn.textContent = isHidden ? 'Hide PIN digits' : 'Show PIN digits';
            digits[0].focus();
        });
    }

    digits.forEach((input, index) => {
        input.addEventListener('input', (e) => {
            if (isLockedOut) return;
            e.target.value = e.target.value.replace(/[^0-9]/g, '').slice(0, 1);
            updateFullPin();
            if (e.target.value && index < digits.length - 1) {
                digits[index + 1].focus();
            }
            maybeAutoSubmitPin();
        });

        input.addEventListener('keydown', (e) => {
            if (e.key === 'Backspace' && !e.target.value && index > 0) {
                digits[index - 1].focus();
                digits[index - 1].value = '';
                updateFullPin();
            }
        });

        input.addEventListener('paste', (e) => {
            if (isLockedOut) return;
            e.preventDefault();
            const pasted = (e.clipboardData || window.clipboardData)
                .getData('text')
                .replace(/[^0-9]/g, '')
                .slice(0, 6);
            if (!pasted) return;
            for (let i = 0; i < digits.length; i++) {
                digits[i].value = pasted[i] || '';
            }
            updateFullPin();
            const nextIdx = Math.min(pasted.length, digits.length - 1);
            digits[nextIdx].focus();
            maybeAutoSubmitPin();
        });
    });

    pinForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (pinPending || isLockedOut) return;

        updateFullPin();
        if (fullPin.value.length !== 6) {
            showMessage('Please enter all 6 digits of your security PIN.');
            const firstEmpty = Array.from(digits).find(d => !d.value) || digits[0];
            firstEmpty.focus();
            return;
        }

        pinPending = true;
        if (verifyBtn) verifyBtn.disabled = true;
        if (authLoader) {
            authLoader.classList.add('active');
            authLoader.setAttribute('aria-hidden', 'false');
        }

        try {
            const formData = new FormData(pinForm);
            const response = await fetch(pinForm.getAttribute('action') || 'verify_pin', {
                method: 'POST',
                body: formData,
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await response.json();

            if (data && data.success) {
                window.location.href = data.redirect;
                return;
            }

            pinPending = false;
            if (authLoader) {
                authLoader.classList.remove('active');
                authLoader.setAttribute('aria-hidden', 'true');
            }

            showMessage((data && data.message) || 'Incorrect PIN.');

            if (data && data.locked) {
                isLockedOut = true;
                digits.forEach(d => { d.disabled = true; d.value = ''; });
                fullPin.value = '';
                if (verifyBtn) verifyBtn.disabled = true;
                if (data.redirect) {
                    setTimeout(() => { window.location.href = data.redirect; }, 2800);
                }
            } else {
                if (verifyBtn) verifyBtn.disabled = false;
                digits.forEach(d => { d.value = ''; });
                fullPin.value = '';
                digits[0].focus();
            }
        } catch (err) {
            pinPending = false;
            if (authLoader) {
                authLoader.classList.remove('active');
                authLoader.setAttribute('aria-hidden', 'true');
            }
            if (verifyBtn) verifyBtn.disabled = false;
            showMessage('Network error occurred. Please try again.');
        }
    });
})();
