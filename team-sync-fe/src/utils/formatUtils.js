
export const formatRupiah = (amount) => {
    if (!amount) return "IDR 0";
    return `IDR ${new Intl.NumberFormat("id-ID", {
        minimumFractionDigits: 0,
    }).format(amount)}`;
};

export const formatIDR = (amount) => {
    return new Intl.NumberFormat("id-ID", {
        style: "currency",
        currency: "IDR",
        minimumFractionDigits: 0,
    }).format(amount || 0);
};

export const formatRupiahCompact = (amount) => {
    const n = Number(amount);
    if (!n) return "IDR 0";
    const abs = Math.abs(n);
    const sign = n < 0 ? "-" : "";
    if (abs >= 1000000000) {
        return `IDR ${sign}${(abs / 1000000000).toFixed(1)}B`;
    } else if (abs >= 1000000) {
        return `IDR ${sign}${(abs / 1000000).toFixed(1)}M`;
    } else if (abs >= 1000) {
        return `IDR ${sign}${(abs / 1000).toFixed(1)}K`;
    }
    return formatRupiah(n);
};

const capitalizeFirst = (str) => {
    if (!str) return "";
    const text = String(str);
    return text.charAt(0).toUpperCase() + text.slice(1).toLowerCase();
};

export const capitalize = (str) => {
    if (!str) return "-";
    const cleaned = String(str).replace(/[_-]/g, " ");
    return capitalizeFirst(cleaned);
};

export const getJobStatusText = (status) => {
    if (!status) return "";
    const map = {
        active: "Active",
        on_leave: "On Leave",
        resigned: "Resigned",
    };
    return map[status] || capitalize(status);
};
