import Swal from 'sweetalert2';
import 'sweetalert2/dist/sweetalert2.min.css';

function startServerClock(clock) {
    const offset = Number(clock.dataset.now) - Date.now();
    const parts = (format) => Object.fromEntries(format.formatToParts(new Date(Date.now() + offset)).map((part) => [part.type, part.value]));
    const options = { timeZone: clock.dataset.timezone, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' };
    let format;
    try {
        format = new Intl.DateTimeFormat('en-CA', options);
    } catch {
        return;
    }
    const time = clock.querySelector('[data-clock-time]');
    const date = clock.querySelector('[data-clock-date]');
    const tick = () => {
        const now = parts(format);
        time.textContent = `${now.hour}:${now.minute}:${now.second}`;
        date.textContent = `${now.year}-${now.month}-${now.day}`;
    };
    tick();
    setInterval(tick, 1000);
}

document.querySelectorAll('[data-server-clock]').forEach(startServerClock);

// Confirmations use SweetAlert2 instead of the native dialog: the click is held until the user accepts, then replayed.
document.addEventListener('click', (event) => {
    const trigger = event.target.closest('[data-confirm]');
    if (!trigger || trigger.disabled) {
        return;
    }
    if (trigger.dataset.confirmed === '1') {
        delete trigger.dataset.confirmed;
        return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    const danger = trigger.classList.contains('danger');
    Swal.fire({
        title: 'Confirmar acción',
        text: trigger.dataset.confirm,
        icon: danger ? 'warning' : 'question',
        showCancelButton: true,
        confirmButtonText: trigger.dataset.confirmButton || 'Sí, continuar',
        cancelButtonText: 'Cancelar',
        reverseButtons: true,
        focusCancel: danger,
        customClass: { popup: 'swal-smartgate', confirmButton: danger ? 'swal-danger' : '' },
    }).then((result) => {
        if (result.isConfirmed && trigger.isConnected) {
            trigger.dataset.confirmed = '1';
            trigger.click();
        }
    });
}, true);
