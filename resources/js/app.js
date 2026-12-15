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
