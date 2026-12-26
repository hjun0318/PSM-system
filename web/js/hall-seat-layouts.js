/**
 * Customizable 2-Type Square Exam Hall Seat Map Engine (Seat vs Non-Seat)
 * JS mirror of includes/hall-seat-layouts.php.
 */
(function (global) {
    function detectHallLayoutType(location) {
        const loc = String(location || '').toUpperCase().trim();
        if (loc.includes('DSI') || loc.includes('SULTAN IBRAHIM')) return 'dsi';
        if (loc.includes('F2')) {
            if (loc.includes('ATAS') || loc.includes('UPPER')) return 'f2_atas';
            if (loc.includes('BAWAH') || loc.includes('LOWER')) return 'f2_bawah';
        }
        if (loc.includes('G3')) return 'g3';
        return 'generic';
    }

    function getPresetConfig(presetKey, fallbackRows, fallbackCols) {
        if (presetKey === 'g3') {
            return {
                rows: 25, cols: 6, numbering: 'col_rtl_ttb',
                front_position: 'top', front_label: 'PAPAN PUTIH • MEJA PENGAWAS',
                non_seats: []
            };
        }
        if (presetKey === 'f2_bawah') {
            const nonSeats = [];
            for (let r = 1; r <= 20; r++) nonSeats.push(`${r}_11`);
            [[6,7,3,4], [18,19,3,4], [6,7,18,19], [18,19,18,19]].forEach(([r1,r2,c1,c2]) => {
                for (let r = r1; r <= r2; r++) {
                    for (let c = c1; c <= c2; c++) nonSeats.push(`${r}_${c}`);
                }
            });
            return {
                rows: 20, cols: 21, numbering: 'col_ltr_ttb',
                front_position: 'top', front_label: 'MEJA PENGAWAS',
                non_seats: nonSeats
            };
        }
        if (presetKey === 'f2_atas') {
            const nonSeats = [];
            for (let r = 1; r <= 21; r++) {
                for (let c = 1; c <= 21; c++) {
                    if (c < 8 || c > 17) nonSeats.push(`${r}_${c}`);
                }
            }
            return {
                rows: 41, cols: 21, numbering: 'col_rtl_btt',
                front_position: 'bottom', front_label: 'MEJA PENGAWAS • PAPAN PUTIH',
                non_seats: nonSeats
            };
        }
        if (presetKey === 'dsi') {
            const nonSeats = [];
            for (let r = 1; r <= 22; r++) nonSeats.push(`${r}_14`);
            for (let c = 1; c <= 27; c++) {
                for (let r = 1; r <= 22; r++) {
                    if ((c === 1 || c === 27) && r >= 17) nonSeats.push(`${r}_${c}`);
                    else if ((c === 2 || c === 26) && r >= 19) nonSeats.push(`${r}_${c}`);
                    else if ((c === 3 || c === 25) && r >= 21) nonSeats.push(`${r}_${c}`);
                    else if ((c === 13 || c === 15) && r === 1) nonSeats.push(`${r}_${c}`);
                    else if ((r === 11 || r === 12) && ((c === 7 || c === 8) || (c === 20 || c === 21))) nonSeats.push(`${r}_${c}`);
                }
            }
            return {
                rows: 22, cols: 27, numbering: 'col_ltr_ttb',
                front_position: 'top', front_label: 'PENTAS • MEJA PENGAWAS',
                non_seats: nonSeats
            };
        }
        return {
            rows: Math.max(1, parseInt(fallbackRows || 10, 10)),
            cols: Math.max(1, parseInt(fallbackCols || 15, 10)),
            numbering: 'col_ltr_ttb',
            front_position: 'top',
            front_label: 'MEJA PENGAWAS / LECTURER DESK',
            non_seats: []
        };
    }

    function buildFromConfig(cfg) {
        const rows = Math.max(1, Math.min(60, parseInt(cfg.rows || 10, 10)));
        const cols = Math.max(1, Math.min(60, parseInt(cfg.cols || 10, 10)));
        const numbering = cfg.numbering || 'col_ltr_ttb';
        const frontPos = cfg.front_position === 'bottom' ? 'bottom' : 'top';
        const frontLabel = (cfg.front_label || 'MEJA PENGAWAS / FRONT').trim();
        const nonSeatSet = new Set(Array.isArray(cfg.non_seats) ? cfg.non_seats.map(String) : []);

        const coords = [];
        if (numbering === 'col_rtl_ttb') {
            for (let c = cols; c >= 1; c--) {
                for (let r = 1; r <= rows; r++) coords.push([r, c]);
            }
        } else if (numbering === 'col_rtl_btt') {
            for (let c = cols; c >= 1; c--) {
                for (let r = rows; r >= 1; r--) coords.push([r, c]);
            }
        } else if (numbering === 'row_ltr_ttb') {
            for (let r = 1; r <= rows; r++) {
                for (let c = 1; c <= cols; c++) coords.push([r, c]);
            }
        } else {
            for (let c = 1; c <= cols; c++) {
                for (let r = 1; r <= rows; r++) coords.push([r, c]);
            }
        }

        const cells = {};
        const seatOrder = [];
        let seat = 1;
        coords.forEach(([r, c]) => {
            const k = `${r}_${c}`;
            if (nonSeatSet.has(k)) {
                cells[k] = { kind: 'non_seat', seat: null, label: '' };
            } else {
                cells[k] = { kind: 'seat', seat, label: String(seat) };
                seatOrder.push({ r, c, seat });
                seat++;
            }
        });

        return {
            type: 'custom',
            rows,
            cols,
            numbering,
            front_position: frontPos,
            front_label: frontLabel,
            non_seats: Array.from(nonSeatSet),
            cells,
            seatOrder,
            capacity: seatOrder.length,
            title: `Custom Layout (${seatOrder.length} Seats)`,
            topLandmarks: frontPos === 'top' ? [frontLabel] : [],
            bottomLandmarks: frontPos === 'bottom' ? [frontLabel] : [],
            leftDoors: [],
            rightDoors: []
        };
    }

    function buildHallLayout(location, fallbackRows, fallbackCols, layoutGridJson) {
        if (layoutGridJson) {
            try {
                const parsed = typeof layoutGridJson === 'string' ? JSON.parse(layoutGridJson) : layoutGridJson;
                if (parsed && parsed.rows && parsed.cols) {
                    return buildFromConfig(parsed);
                }
            } catch (e) {}
        }
        const presetType = detectHallLayoutType(location);
        const cfg = getPresetConfig(presetType, fallbackRows, fallbackCols);
        return buildFromConfig(cfg);
    }

    global.PSMHallLayouts = {
        detectHallLayoutType,
        getPresetConfig,
        buildFromConfig,
        buildHallLayout
    };
})(window);
