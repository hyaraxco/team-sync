export function debounce(fn, wait = 0) {
    let timerId = null;

    const debounced = function (...args) {
        clearTimeout(timerId);

        timerId = setTimeout(() => {
            timerId = null;
            fn.apply(this, args);
        }, wait);
    };

    debounced.cancel = () => {
        clearTimeout(timerId);
        timerId = null;
    };

    return debounced;
}
