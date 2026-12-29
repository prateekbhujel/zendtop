#ifndef ZENDTOP_TTY_H
#define ZENDTOP_TTY_H

#include "php.h"

#include <stdbool.h>
#include <stdint.h>
#include <string.h>

#ifdef PHP_WIN32
#include <wchar.h>
#include <windows.h>
#ifndef ENABLE_VIRTUAL_TERMINAL_PROCESSING
#define ENABLE_VIRTUAL_TERMINAL_PROCESSING 0x0004
#endif
#ifndef ENABLE_QUICK_EDIT_MODE
#define ENABLE_QUICK_EDIT_MODE 0x0040
#endif
#ifndef ENABLE_EXTENDED_FLAGS
#define ENABLE_EXTENDED_FLAGS 0x0080
#endif

static bool zt_tty_active = false;
static bool zt_tty_alt_screen = false;
static HANDLE zt_win_in = INVALID_HANDLE_VALUE;
static HANDLE zt_win_out = INVALID_HANDLE_VALUE;
static DWORD zt_win_orig_in_mode = 0;
static DWORD zt_win_orig_out_mode = 0;
static UINT zt_win_orig_in_cp = 0;
static UINT zt_win_orig_out_cp = 0;
static bool zt_win_has_in_mode = false;
static bool zt_win_has_out_mode = false;
static bool zt_win_has_pushback = false;
static wchar_t zt_win_pushback = 0;
static bool zt_win_pending_resize = false;

static void zt_tty_write_raw(const char *s, size_t len) {
    if (zt_win_out == INVALID_HANDLE_VALUE || len == 0) {
        return;
    }
    size_t off = 0;
    while (off < len) {
        DWORD chunk = (len - off > 65536) ? 65536 : (DWORD)(len - off);
        DWORD written = 0;
        if (!WriteFile(zt_win_out, s + off, chunk, &written, NULL) || written == 0) {
            break;
        }
        off += (size_t)written;
    }
}

static bool zt_tty_enter_native(bool inline_mode) {
    if (zt_tty_active) {
        return true;
    }

    zt_win_in = GetStdHandle(STD_INPUT_HANDLE);
    zt_win_out = GetStdHandle(STD_OUTPUT_HANDLE);
    if (zt_win_in == INVALID_HANDLE_VALUE || zt_win_out == INVALID_HANDLE_VALUE) {
        return false;
    }

    zt_win_has_in_mode = GetConsoleMode(zt_win_in, &zt_win_orig_in_mode) != 0;
    zt_win_has_out_mode = GetConsoleMode(zt_win_out, &zt_win_orig_out_mode) != 0;
    if (!zt_win_has_in_mode || !zt_win_has_out_mode) {
        return false;
    }

    zt_win_orig_out_cp = GetConsoleOutputCP();
    zt_win_orig_in_cp = GetConsoleCP();
    SetConsoleOutputCP(65001);
    SetConsoleCP(65001);

    DWORD out_mode = zt_win_orig_out_mode | ENABLE_VIRTUAL_TERMINAL_PROCESSING;
    SetConsoleMode(zt_win_out, out_mode);

    DWORD in_mode = (zt_win_orig_in_mode & ~(ENABLE_LINE_INPUT | ENABLE_ECHO_INPUT | ENABLE_PROCESSED_INPUT | ENABLE_QUICK_EDIT_MODE))
        | ENABLE_WINDOW_INPUT
        | ENABLE_EXTENDED_FLAGS;
    SetConsoleMode(zt_win_in, in_mode);

    zt_win_has_pushback = false;
    zt_win_pushback = 0;
    zt_win_pending_resize = false;
    zt_tty_active = true;
    zt_tty_alt_screen = !inline_mode;
    if (inline_mode) {
        const char seq[] = "\x1b[?25l";
        zt_tty_write_raw(seq, sizeof(seq) - 1);
    } else {
        const char seq[] = "\x1b[?1049h\x1b[?25l\x1b[2J\x1b[H";
        zt_tty_write_raw(seq, sizeof(seq) - 1);
    }
    return true;
}

static void zt_tty_leave_native(void) {
    if (!zt_tty_active) {
        return;
    }
    if (zt_tty_alt_screen) {
        const char seq[] = "\x1b[0m\x1b[?25h\x1b[?1049l";
        zt_tty_write_raw(seq, sizeof(seq) - 1);
    } else {
        const char seq[] = "\x1b[0m\x1b[?25h";
        zt_tty_write_raw(seq, sizeof(seq) - 1);
    }

    if (zt_win_has_in_mode && zt_win_in != INVALID_HANDLE_VALUE) {
        SetConsoleMode(zt_win_in, zt_win_orig_in_mode);
    }
    if (zt_win_has_out_mode && zt_win_out != INVALID_HANDLE_VALUE) {
        SetConsoleMode(zt_win_out, zt_win_orig_out_mode);
    }
    if (zt_win_orig_out_cp != 0) {
        SetConsoleOutputCP(zt_win_orig_out_cp);
    }
    if (zt_win_orig_in_cp != 0) {
        SetConsoleCP(zt_win_orig_in_cp);
    }
    zt_win_has_pushback = false;
    zt_win_pushback = 0;
    zt_win_pending_resize = false;
    zt_tty_active = false;
}

static bool zt_tty_size_native(int *cols, int *rows) {
    HANDLE hOut = zt_tty_active ? zt_win_out : GetStdHandle(STD_OUTPUT_HANDLE);
    if (hOut == INVALID_HANDLE_VALUE) {
        return false;
    }
    CONSOLE_SCREEN_BUFFER_INFO csbi;
    if (!GetConsoleScreenBufferInfo(hOut, &csbi)) {
        return false;
    }
    int c = (int)(csbi.srWindow.Right - csbi.srWindow.Left + 1);
    int r = (int)(csbi.srWindow.Bottom - csbi.srWindow.Top + 1);
    if (c <= 0 || r <= 0) {
        return false;
    }
    *cols = c;
    *rows = r;
    return true;
}

static void zt_win_pushback_char(wchar_t ch) {
    zt_win_pushback = ch;
    zt_win_has_pushback = true;
}

static zend_string *zt_win_encode_utf16(const wchar_t *wbuf, int wlen) {
    char utf8[8];
    int n = WideCharToMultiByte(CP_UTF8, 0, wbuf, wlen, utf8, (int)sizeof(utf8), NULL, NULL);
    if (n <= 0) {
        return NULL;
    }
    return zend_string_init(utf8, (size_t)n, 0);
}

static bool zt_win_next_char(HANDLE hIn, DWORD wait_ms, wchar_t *out_ch) {
    if (zt_win_has_pushback) {
        *out_ch = zt_win_pushback;
        zt_win_has_pushback = false;
        return true;
    }
    ULONGLONG deadline = GetTickCount64() + wait_ms;
    for (;;) {
        ULONGLONG now = GetTickCount64();
        DWORD rem = (now >= deadline) ? 0 : (DWORD)(deadline - now);
        DWORD w = WaitForSingleObject(hIn, rem);
        if (w != WAIT_OBJECT_0) {
            return false;
        }
        INPUT_RECORD rec;
        DWORD count = 0;
        if (!ReadConsoleInputW(hIn, &rec, 1, &count) || count == 0) {
            return false;
        }
        if (rec.EventType == WINDOW_BUFFER_SIZE_EVENT) {
            zt_win_pending_resize = true;
            continue;
        }
        if (rec.EventType == KEY_EVENT && rec.Event.KeyEvent.bKeyDown && rec.Event.KeyEvent.uChar.UnicodeChar != 0) {
            *out_ch = rec.Event.KeyEvent.uChar.UnicodeChar;
            return true;
        }
    }
}

static zend_string *zt_win_decode_char(HANDLE hIn, wchar_t wc) {
    if (wc == 3) {
        return zend_string_init("\x03", 1, 0);
    }
    if (wc == 13 || wc == 10) {
        return zend_string_init("enter", 5, 0);
    }
    if (wc == 8 || wc == 127) {
        return zend_string_init("backspace", 9, 0);
    }
    if (wc == 9) {
        return zend_string_init("tab", 3, 0);
    }
    if (wc >= 0xD800 && wc <= 0xDBFF) {
        wchar_t low = 0;
        if (zt_win_next_char(hIn, 15, &low)) {
            if (low >= 0xDC00 && low <= 0xDFFF) {
                wchar_t pair[2] = { wc, low };
                return zt_win_encode_utf16(pair, 2);
            }
            zt_win_pushback_char(low);
        }
    }
    return zt_win_encode_utf16(&wc, 1);
}

static zend_string *zt_tty_read_key_native(int timeout_ms) {
    HANDLE hIn = zt_tty_active ? zt_win_in : GetStdHandle(STD_INPUT_HANDLE);
    if (hIn == INVALID_HANDLE_VALUE) {
        return NULL;
    }

    if (timeout_ms < 0) timeout_ms = 0;
    ULONGLONG deadline = GetTickCount64() + (ULONGLONG)timeout_ms;

    for (;;) {
        if (zt_win_pending_resize) {
            zt_win_pending_resize = false;
            return zend_string_init("resize", 6, 0);
        }
        if (zt_win_has_pushback) {
            wchar_t pushed = zt_win_pushback;
            zt_win_has_pushback = false;
            if (pushed == 0x1B) {
                return zend_string_init("escape", 6, 0);
            }
            zend_string *decoded = zt_win_decode_char(hIn, pushed);
            if (decoded) {
                return decoded;
            }
            continue;
        }

        ULONGLONG now = GetTickCount64();
        DWORD rem = (now >= deadline) ? 0 : (DWORD)(deadline - now);
        DWORD w = WaitForSingleObject(hIn, rem);
        if (w == WAIT_FAILED) {
            return zend_string_init("\x03", 1, 0);
        }
        if (w != WAIT_OBJECT_0) {
            return NULL;
        }

        INPUT_RECORD rec;
        DWORD count = 0;
        if (!ReadConsoleInputW(hIn, &rec, 1, &count)) {
            DWORD err = GetLastError();
            if (err == ERROR_BROKEN_PIPE || err == ERROR_INVALID_HANDLE || err == ERROR_PIPE_NOT_CONNECTED) {
                return zend_string_init("\x03", 1, 0);
            }
            return NULL;
        }
        if (count == 0) {
            return NULL;
        }

        if (rec.EventType == WINDOW_BUFFER_SIZE_EVENT) {
            return zend_string_init("resize", 6, 0);
        }

        if (rec.EventType != KEY_EVENT || !rec.Event.KeyEvent.bKeyDown) {
            continue;
        }

        const KEY_EVENT_RECORD *ke = &rec.Event.KeyEvent;
        WORD vk = ke->wVirtualKeyCode;
        wchar_t wc = ke->uChar.UnicodeChar;
        DWORD ctrl = ke->dwControlKeyState;

        if ((ctrl & (LEFT_CTRL_PRESSED | RIGHT_CTRL_PRESSED)) && (vk == 'C' || wc == 3)) {
            return zend_string_init("\x03", 1, 0);
        }

        switch (vk) {
            case VK_UP:     return zend_string_init("up", 2, 0);
            case VK_DOWN:   return zend_string_init("down", 4, 0);
            case VK_LEFT:   return zend_string_init("left", 4, 0);
            case VK_RIGHT:  return zend_string_init("right", 5, 0);
            case VK_PRIOR:  return zend_string_init("pageup", 6, 0);
            case VK_NEXT:   return zend_string_init("pagedown", 8, 0);
            case VK_HOME:   return zend_string_init("home", 4, 0);
            case VK_END:    return zend_string_init("end", 3, 0);
            case VK_DELETE: return zend_string_init("delete", 6, 0);
            case VK_RETURN: return zend_string_init("enter", 5, 0);
            case VK_BACK:   return zend_string_init("backspace", 9, 0);
            case VK_TAB:
                if (ctrl & SHIFT_PRESSED) {
                    return zend_string_init("backtab", 7, 0);
                }
                return zend_string_init("tab", 3, 0);
            default:
                break;
        }

        if (wc == 0x1B || vk == VK_ESCAPE) {
            /* Handle ConPTY / SSH VT sequences arriving as ESC + '[' / 'O' */
            wchar_t c1 = 0;
            if (zt_win_next_char(hIn, 15, &c1)) {
                if (c1 == L'[') {
                    wchar_t seq[32];
                    size_t slen = 0;
                    wchar_t fin = 0;
                    while (slen < sizeof(seq) / sizeof(seq[0])) {
                        wchar_t c = 0;
                        if (!zt_win_next_char(hIn, 15, &c)) {
                            break;
                        }
                        if (c >= 0x40 && c <= 0x7E) {
                            fin = c;
                            break;
                        }
                        if (c >= 0x20 && c <= 0x3F) {
                            seq[slen++] = c;
                            continue;
                        }
                        zt_win_pushback_char(c);
                        break;
                    }
                    if (fin != 0) {
                        if (slen == 0) {
                            if (fin == L'A') return zend_string_init("up", 2, 0);
                            if (fin == L'B') return zend_string_init("down", 4, 0);
                            if (fin == L'C') return zend_string_init("right", 5, 0);
                            if (fin == L'D') return zend_string_init("left", 4, 0);
                            if (fin == L'H') return zend_string_init("home", 4, 0);
                            if (fin == L'F') return zend_string_init("end", 3, 0);
                            if (fin == L'Z') return zend_string_init("backtab", 7, 0);
                            continue;
                        }
                        if (fin == L'~' && slen == 1) {
                            if (seq[0] == L'5') return zend_string_init("pageup", 6, 0);
                            if (seq[0] == L'6') return zend_string_init("pagedown", 8, 0);
                            if (seq[0] == L'1' || seq[0] == L'7') return zend_string_init("home", 4, 0);
                            if (seq[0] == L'4' || seq[0] == L'8') return zend_string_init("end", 3, 0);
                            if (seq[0] == L'3') return zend_string_init("delete", 6, 0);
                            continue;
                        }
                        /* Unknown or modified CSI sequence (Ctrl+Arrow, F-keys, mouse, focus): discard cleanly */
                        continue;
                    }
                    if (slen == 0) {
                        if (!zt_win_has_pushback) {
                            zt_win_pushback_char(c1);
                        }
                        return zend_string_init("escape", 6, 0);
                    }
                    continue;
                }
                if (c1 == L'O') {
                    wchar_t c2 = 0;
                    if (zt_win_next_char(hIn, 15, &c2)) {
                        if (c2 == L'A') return zend_string_init("up", 2, 0);
                        if (c2 == L'B') return zend_string_init("down", 4, 0);
                        if (c2 == L'C') return zend_string_init("right", 5, 0);
                        if (c2 == L'D') return zend_string_init("left", 4, 0);
                        if (c2 == L'H') return zend_string_init("home", 4, 0);
                        if (c2 == L'F') return zend_string_init("end", 3, 0);
                        continue;
                    }
                    zt_win_pushback_char(c1);
                    return zend_string_init("escape", 6, 0);
                }
                zt_win_pushback_char(c1);
            }
            return zend_string_init("escape", 6, 0);
        }

        if (wc == 0) {
            continue;
        }
        zend_string *decoded = zt_win_decode_char(hIn, wc);
        if (decoded) {
            return decoded;
        }
    }
}

static bool zt_win_wide_contains_ci(const wchar_t *haystack, size_t hay_len, const wchar_t *needle) {
    size_t needle_len = wcslen(needle);
    if (needle_len == 0 || hay_len < needle_len) {
        return false;
    }
    for (size_t i = 0; i + needle_len <= hay_len; i++) {
        size_t j = 0;
        for (; j < needle_len; j++) {
            wchar_t a = haystack[i + j];
            wchar_t b = needle[j];
            if (a >= L'A' && a <= L'Z') a = (wchar_t)(a - L'A' + L'a');
            if (b >= L'A' && b <= L'Z') b = (wchar_t)(b - L'A' + L'a');
            if (a != b) {
                break;
            }
        }
        if (j == needle_len) {
            return true;
        }
    }
    return false;
}

static bool zt_win_handle_is_mintty_pty(HANDLE h) {
    if (h == INVALID_HANDLE_VALUE || h == NULL) {
        return false;
    }
    if (GetFileType(h) != FILE_TYPE_PIPE) {
        return false;
    }
    struct {
        DWORD FileNameLength;
        WCHAR FileName[512];
    } info;
    memset(&info, 0, sizeof(info));
    if (!GetFileInformationByHandleEx(h, FileNameInfo, &info, (DWORD)sizeof(info))) {
        return false;
    }
    size_t wlen = info.FileNameLength / sizeof(WCHAR);
    if (wlen > 512) {
        wlen = 512;
    }
    bool is_msys_or_cyg = zt_win_wide_contains_ci(info.FileName, wlen, L"msys-")
        || zt_win_wide_contains_ci(info.FileName, wlen, L"cygwin-");
    if (!is_msys_or_cyg) {
        return false;
    }
    return zt_win_wide_contains_ci(info.FileName, wlen, L"-pty")
        && (zt_win_wide_contains_ci(info.FileName, wlen, L"-from-master")
            || zt_win_wide_contains_ci(info.FileName, wlen, L"-to-master"));
}

static bool zt_tty_is_mintty_native(void) {
    return zt_win_handle_is_mintty_pty(GetStdHandle(STD_INPUT_HANDLE))
        && zt_win_handle_is_mintty_pty(GetStdHandle(STD_OUTPUT_HANDLE));
}

#else /* POSIX: Linux (glibc / Alpine musl) & macOS */

#include <errno.h>
#include <poll.h>
#include <signal.h>
#include <sys/ioctl.h>
#include <termios.h>
#include <unistd.h>

static bool zt_tty_active = false;
static bool zt_tty_alt_screen = false;
static struct termios zt_orig_termios;
static struct sigaction zt_orig_sigwinch;
static bool zt_sigwinch_installed = false;
static volatile sig_atomic_t zt_winch_flag = 0;
static unsigned char zt_in_buf[64];
static size_t zt_in_len = 0;
static bool zt_in_eof = false;

static void zt_sigwinch_handler(int sig) {
    (void)sig;
    zt_winch_flag = 1;
}

static void zt_tty_write_raw(const char *s, size_t len) {
    size_t off = 0;
    while (off < len) {
        ssize_t n = write(STDOUT_FILENO, s + off, len - off);
        if (n < 0) {
            if (errno == EINTR) continue;
            break;
        }
        off += (size_t)n;
    }
}

static bool zt_tty_enter_native(bool inline_mode) {
    if (zt_tty_active) {
        return true;
    }
    if (!isatty(STDIN_FILENO) || !isatty(STDOUT_FILENO)) {
        return false;
    }
    if (tcgetattr(STDIN_FILENO, &zt_orig_termios) != 0) {
        return false;
    }

    struct termios raw = zt_orig_termios;
    raw.c_iflag &= ~(unsigned long)(IXON | ICRNL | BRKINT | INPCK | ISTRIP);
    raw.c_lflag &= ~(unsigned long)(ECHO | ICANON | ISIG | IEXTEN);
    raw.c_cc[VMIN] = 0;
    raw.c_cc[VTIME] = 0;

    if (tcsetattr(STDIN_FILENO, inline_mode ? TCSADRAIN : TCSAFLUSH, &raw) != 0) {
        return false;
    }

    struct sigaction sa;
    memset(&sa, 0, sizeof(sa));
    sa.sa_handler = zt_sigwinch_handler;
    sigemptyset(&sa.sa_mask);
    sa.sa_flags = 0; /* No SA_RESTART so poll() wakes immediately on resize */
    if (sigaction(SIGWINCH, &sa, &zt_orig_sigwinch) == 0) {
        zt_sigwinch_installed = true;
    }

    zt_winch_flag = 0;
    zt_in_len = 0;
    zt_in_eof = false;
    zt_tty_active = true;
    zt_tty_alt_screen = !inline_mode;

    if (inline_mode) {
        const char seq[] = "\x1b[?25l";
        zt_tty_write_raw(seq, sizeof(seq) - 1);
    } else {
        const char seq[] = "\x1b[?1049h\x1b[?25l\x1b[2J\x1b[H";
        zt_tty_write_raw(seq, sizeof(seq) - 1);
    }
    return true;
}

static void zt_tty_leave_native(void) {
    if (!zt_tty_active) {
        return;
    }
    if (zt_tty_alt_screen) {
        const char seq[] = "\x1b[0m\x1b[?25h\x1b[?1049l";
        zt_tty_write_raw(seq, sizeof(seq) - 1);
    } else {
        const char seq[] = "\x1b[0m\x1b[?25h";
        zt_tty_write_raw(seq, sizeof(seq) - 1);
    }

    tcsetattr(STDIN_FILENO, TCSAFLUSH, &zt_orig_termios);
    if (zt_sigwinch_installed) {
        sigaction(SIGWINCH, &zt_orig_sigwinch, NULL);
        zt_sigwinch_installed = false;
    }
    zt_in_len = 0;
    zt_in_eof = false;
    zt_tty_active = false;
}

static bool zt_tty_size_native(int *cols, int *rows) {
    struct winsize ws;
    memset(&ws, 0, sizeof(ws));
    if (ioctl(STDOUT_FILENO, TIOCGWINSZ, &ws) == 0 && ws.ws_col > 0 && ws.ws_row > 0) {
        *cols = (int)ws.ws_col;
        *rows = (int)ws.ws_row;
        return true;
    }
    if (ioctl(STDIN_FILENO, TIOCGWINSZ, &ws) == 0 && ws.ws_col > 0 && ws.ws_row > 0) {
        *cols = (int)ws.ws_col;
        *rows = (int)ws.ws_row;
        return true;
    }
    return false;
}

static void zt_in_consume(size_t n) {
    if (n >= zt_in_len) {
        zt_in_len = 0;
        return;
    }
    memmove(zt_in_buf, zt_in_buf + n, zt_in_len - n);
    zt_in_len -= n;
}

static bool zt_in_fill(int timeout_ms) {
    if (zt_in_len >= sizeof(zt_in_buf)) {
        return true;
    }
    struct pollfd pfd;
    pfd.fd = STDIN_FILENO;
    pfd.events = POLLIN;
    pfd.revents = 0;
    int r = poll(&pfd, 1, timeout_ms);
    if (r <= 0) {
        return false;
    }
    if (pfd.revents & (POLLIN | POLLHUP)) {
        ssize_t n = read(STDIN_FILENO, zt_in_buf + zt_in_len, sizeof(zt_in_buf) - zt_in_len);
        if (n > 0) {
            zt_in_eof = false;
            zt_in_len += (size_t)n;
            return true;
        }
        if (n == 0 || (n < 0 && errno != EINTR && errno != EAGAIN && errno != EWOULDBLOCK)) {
            zt_in_eof = true;
        }
        return false;
    }
    if (pfd.revents & (POLLERR | POLLNVAL)) {
        zt_in_eof = true;
    }
    return false;
}

static zend_string *zt_tty_read_key_native(int timeout_ms) {
    if (zt_winch_flag) {
        zt_winch_flag = 0;
        return zend_string_init("resize", 6, 0);
    }

    if (zt_in_len == 0) {
        if (zt_in_eof) {
            return zend_string_init("\x03", 1, 0);
        }
        if (!zt_in_fill(timeout_ms < 0 ? 0 : timeout_ms)) {
            if (zt_winch_flag) {
                zt_winch_flag = 0;
                return zend_string_init("resize", 6, 0);
            }
            if (zt_in_eof) {
                return zend_string_init("\x03", 1, 0);
            }
            return NULL;
        }
    }

    while (zt_in_len > 0) {
        unsigned char b = zt_in_buf[0];

        if (b == 0x1B) {
            if (zt_in_len == 1) {
                zt_in_fill(15);
            }
            if (zt_in_len == 1) {
                zt_in_consume(1);
                return zend_string_init("escape", 6, 0);
            }
            unsigned char b1 = zt_in_buf[1];
            if (b1 == '[') {
                if (zt_in_len < 3) {
                    zt_in_fill(15);
                }
                /* Find CSI final byte in 0x40..0x7E */
                size_t end = 2;
                while (end < zt_in_len && !(zt_in_buf[end] >= 0x40 && zt_in_buf[end] <= 0x7E)) {
                    end++;
                }
                if (end >= zt_in_len) {
                    zt_in_fill(15);
                    while (end < zt_in_len && !(zt_in_buf[end] >= 0x40 && zt_in_buf[end] <= 0x7E)) {
                        end++;
                    }
                }
                if (end < zt_in_len) {
                    unsigned char fin = zt_in_buf[end];
                    size_t seq_len = end + 1;
                    if (seq_len == 3) {
                        zt_in_consume(3);
                        if (fin == 'A') return zend_string_init("up", 2, 0);
                        if (fin == 'B') return zend_string_init("down", 4, 0);
                        if (fin == 'C') return zend_string_init("right", 5, 0);
                        if (fin == 'D') return zend_string_init("left", 4, 0);
                        if (fin == 'H') return zend_string_init("home", 4, 0);
                        if (fin == 'F') return zend_string_init("end", 3, 0);
                        if (fin == 'Z') return zend_string_init("backtab", 7, 0);
                        continue;
                    }
                    if (fin == '~' && seq_len == 4) {
                        unsigned char code = zt_in_buf[2];
                        zt_in_consume(4);
                        if (code == '5') return zend_string_init("pageup", 6, 0);
                        if (code == '6') return zend_string_init("pagedown", 8, 0);
                        if (code == '1' || code == '7') return zend_string_init("home", 4, 0);
                        if (code == '4' || code == '8') return zend_string_init("end", 3, 0);
                        if (code == '3') return zend_string_init("delete", 6, 0);
                        continue;
                    }
                    /* Unknown CSI sequence (e.g. mouse / focus / modified arrow): discard cleanly */
                    zt_in_consume(seq_len);
                    continue;
                }
                zt_in_consume(1);
                return zend_string_init("escape", 6, 0);
            }
            if (b1 == 'O') {
                if (zt_in_len < 3) {
                    zt_in_fill(15);
                }
                if (zt_in_len >= 3) {
                    unsigned char b2 = zt_in_buf[2];
                    zt_in_consume(3);
                    if (b2 == 'A') return zend_string_init("up", 2, 0);
                    if (b2 == 'B') return zend_string_init("down", 4, 0);
                    if (b2 == 'C') return zend_string_init("right", 5, 0);
                    if (b2 == 'D') return zend_string_init("left", 4, 0);
                    if (b2 == 'H') return zend_string_init("home", 4, 0);
                    if (b2 == 'F') return zend_string_init("end", 3, 0);
                    continue;
                }
            }
            zt_in_consume(1);
            return zend_string_init("escape", 6, 0);
        }

        if (b == '\r' || b == '\n') {
            zt_in_consume(1);
            return zend_string_init("enter", 5, 0);
        }
        if (b == 0x7F || b == 0x08) {
            zt_in_consume(1);
            return zend_string_init("backspace", 9, 0);
        }
        if (b == '\t') {
            zt_in_consume(1);
            return zend_string_init("tab", 3, 0);
        }
        if (b == 0x03) {
            zt_in_consume(1);
            return zend_string_init("\x03", 1, 0);
        }

        /* Determine UTF-8 sequence length */
        size_t ulen = 1;
        if ((b & 0xE0) == 0xC0) ulen = 2;
        else if ((b & 0xF0) == 0xE0) ulen = 3;
        else if ((b & 0xF8) == 0xF0) ulen = 4;
        if (ulen > zt_in_len) {
            zt_in_fill(10);
            if (ulen > zt_in_len) ulen = 1;
        }
        zend_string *res = zend_string_init((const char *)zt_in_buf, ulen, 0);
        zt_in_consume(ulen);
        return res;
    }

    return NULL;
}

static bool zt_tty_is_mintty_native(void) {
    return false;
}

#endif /* PHP_WIN32 */

/* ---- PHP userland bindings ---- */

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zendtop_tty_enter, 0, 0, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, inline, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zendtop_tty_leave, 0, 0, IS_VOID, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(arginfo_zendtop_tty_size, 0, 0, MAY_BE_ARRAY | MAY_BE_FALSE)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zendtop_tty_read_key, 0, 0, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, timeout_ms, IS_LONG, 0, "50")
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_zendtop_tty_is_mintty, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(zendtop_tty_enter) {
    bool inline_mode = false;
    ZEND_PARSE_PARAMETERS_START(0, 1)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(inline_mode)
    ZEND_PARSE_PARAMETERS_END();
    RETURN_BOOL(zt_tty_enter_native(inline_mode));
}

static PHP_FUNCTION(zendtop_tty_leave) {
    (void)return_value;
    ZEND_PARSE_PARAMETERS_NONE();
    zt_tty_leave_native();
}

static PHP_FUNCTION(zendtop_tty_size) {
    ZEND_PARSE_PARAMETERS_NONE();
    int cols = 0, rows = 0;
    if (!zt_tty_size_native(&cols, &rows)) {
        RETURN_FALSE;
    }
    array_init_size(return_value, 2);
    add_assoc_long(return_value, "cols", cols);
    add_assoc_long(return_value, "rows", rows);
}

static PHP_FUNCTION(zendtop_tty_read_key) {
    zend_long timeout_ms = 50;
    ZEND_PARSE_PARAMETERS_START(0, 1)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(timeout_ms)
    ZEND_PARSE_PARAMETERS_END();

    zend_string *key = zt_tty_read_key_native((int)timeout_ms);
    if (!key) {
        RETURN_NULL();
    }
    RETURN_STR(key);
}

static PHP_FUNCTION(zendtop_tty_is_mintty) {
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_BOOL(zt_tty_is_mintty_native());
}

#endif /* ZENDTOP_TTY_H */
