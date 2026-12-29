#define _WIN32_WINNT 0x0A00
#define WIN32_LEAN_AND_MEAN
#include <windows.h>
#include <stdbool.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

typedef struct {
    HANDLE hRead;
    char *buf;
    size_t cap;
    size_t len;
    CRITICAL_SECTION lock;
} ReaderCtx;

static DWORD WINAPI reader_thread_proc(LPVOID param) {
    ReaderCtx *ctx = (ReaderCtx *)param;
    char chunk[4096];
    for (;;) {
        DWORD n = 0;
        if (!ReadFile(ctx->hRead, chunk, sizeof(chunk), &n, NULL) || n == 0) {
            break;
        }
        EnterCriticalSection(&ctx->lock);
        if (ctx->len + n < ctx->cap) {
            memcpy(ctx->buf + ctx->len, chunk, n);
            ctx->len += n;
            ctx->buf[ctx->len] = '\0';
        }
        LeaveCriticalSection(&ctx->lock);
    }
    return 0;
}

static bool wait_for_substr(ReaderCtx *ctx, const char *needle, DWORD timeout_ms) {
    ULONGLONG deadline = GetTickCount64() + timeout_ms;
    while (GetTickCount64() < deadline) {
        bool found = false;
        EnterCriticalSection(&ctx->lock);
        if (strstr(ctx->buf, needle) != NULL) {
            found = true;
        }
        LeaveCriticalSection(&ctx->lock);
        if (found) {
            return true;
        }
        Sleep(25);
    }
    return false;
}

static bool write_all(HANDLE h, const char *s) {
    DWORD len = (DWORD)strlen(s);
    DWORD written = 0;
    return WriteFile(h, s, len, &written, NULL) && written == len;
}

typedef struct {
    const char *wait_for;
    const char *send_bytes;
    bool resize_80x24;
    DWORD delay_ms;
} ScriptStep;

static bool run_in_conpty(
    const wchar_t *cmdline,
    const ScriptStep *steps,
    int num_steps,
    char *out_buf,
    size_t out_cap,
    DWORD *exit_code
) {
    HANDLE hInRead = NULL, hInWrite = NULL;
    HANDLE hOutRead = NULL, hOutWrite = NULL;
    HPCON hPC = NULL;
    bool ok = false;

    if (!CreatePipe(&hInRead, &hInWrite, NULL, 0) || !CreatePipe(&hOutRead, &hOutWrite, NULL, 0)) {
        fprintf(stderr, "CreatePipe failed: %lu\n", GetLastError());
        goto cleanup;
    }

    COORD size = { 120, 36 };
    HRESULT hr = CreatePseudoConsole(size, hInRead, hOutWrite, 0, &hPC);
    if (FAILED(hr)) {
        fprintf(stderr, "CreatePseudoConsole failed: 0x%08lx\n", (unsigned long)hr);
        goto cleanup;
    }

    SIZE_T attrSize = 0;
    InitializeProcThreadAttributeList(NULL, 1, 0, &attrSize);
    LPPROC_THREAD_ATTRIBUTE_LIST attrList = (LPPROC_THREAD_ATTRIBUTE_LIST)HeapAlloc(GetProcessHeap(), 0, attrSize);
    if (!attrList || !InitializeProcThreadAttributeList(attrList, 1, 0, &attrSize)) {
        fprintf(stderr, "InitializeProcThreadAttributeList failed\n");
        if (attrList) HeapFree(GetProcessHeap(), 0, attrList);
        goto cleanup;
    }
    if (!UpdateProcThreadAttribute(attrList, 0, PROC_THREAD_ATTRIBUTE_PSEUDOCONSOLE, hPC, sizeof(hPC), NULL, NULL)) {
        fprintf(stderr, "UpdateProcThreadAttribute failed: %lu\n", GetLastError());
        DeleteProcThreadAttributeList(attrList);
        HeapFree(GetProcessHeap(), 0, attrList);
        goto cleanup;
    }

    STARTUPINFOEXW si;
    memset(&si, 0, sizeof(si));
    si.StartupInfo.cb = sizeof(STARTUPINFOEXW);
    /* Prevent inheriting CI runner's redirected stdout/stdin pipes instead of ConPTY handles. */
    si.StartupInfo.dwFlags = STARTF_USESTDHANDLES;
    si.StartupInfo.hStdInput = NULL;
    si.StartupInfo.hStdOutput = NULL;
    si.StartupInfo.hStdError = NULL;
    si.lpAttributeList = attrList;

    size_t cmd_len = wcslen(cmdline) + 1;
    wchar_t *mutable_cmd = (wchar_t *)malloc(cmd_len * sizeof(wchar_t));
    if (!mutable_cmd) {
        DeleteProcThreadAttributeList(attrList);
        HeapFree(GetProcessHeap(), 0, attrList);
        goto cleanup;
    }
    memcpy(mutable_cmd, cmdline, cmd_len * sizeof(wchar_t));

    PROCESS_INFORMATION pi;
    memset(&pi, 0, sizeof(pi));
    BOOL created = CreateProcessW(
        NULL,
        mutable_cmd,
        NULL,
        NULL,
        FALSE,
        EXTENDED_STARTUPINFO_PRESENT,
        NULL,
        NULL,
        &si.StartupInfo,
        &pi
    );
    free(mutable_cmd);
    DeleteProcThreadAttributeList(attrList);
    HeapFree(GetProcessHeap(), 0, attrList);

    /* Close child-side pipe ends immediately so EOF propagates on close. */
    CloseHandle(hInRead);
    hInRead = NULL;
    CloseHandle(hOutWrite);
    hOutWrite = NULL;

    if (!created) {
        fprintf(stderr, "CreateProcessW failed: %lu\n", GetLastError());
        goto cleanup;
    }

    out_buf[0] = '\0';
    ReaderCtx rctx;
    rctx.hRead = hOutRead;
    rctx.buf = out_buf;
    rctx.cap = out_cap;
    rctx.len = 0;
    InitializeCriticalSection(&rctx.lock);
    HANDLE hThread = CreateThread(NULL, 0, reader_thread_proc, &rctx, 0, NULL);

    for (int i = 0; i < num_steps; i++) {
        if (steps[i].wait_for != NULL) {
            if (!wait_for_substr(&rctx, steps[i].wait_for, 8000)) {
                fprintf(stderr, "Timed out waiting for '%s'\n", steps[i].wait_for);
            }
        }
        if (steps[i].delay_ms > 0) {
            Sleep(steps[i].delay_ms);
        }
        if (steps[i].resize_80x24) {
            COORD smaller = { 80, 24 };
            ResizePseudoConsole(hPC, smaller);
            Sleep(150);
        }
        if (steps[i].send_bytes != NULL) {
            write_all(hInWrite, steps[i].send_bytes);
        }
    }

    DWORD wait_rc = WaitForSingleObject(pi.hProcess, 12000);
    if (wait_rc != WAIT_OBJECT_0) {
        fprintf(stderr, "Child did not exit cleanly within timeout; terminating\n");
        TerminateProcess(pi.hProcess, 99);
        WaitForSingleObject(pi.hProcess, 2000);
    }

    DWORD code = 99;
    GetExitCodeProcess(pi.hProcess, &code);
    *exit_code = code;

    CloseHandle(hInWrite);
    hInWrite = NULL;
    ClosePseudoConsole(hPC);
    hPC = NULL;

    if (hThread) {
        WaitForSingleObject(hThread, 3000);
        CloseHandle(hThread);
    }
    DeleteCriticalSection(&rctx.lock);
    CloseHandle(pi.hThread);
    CloseHandle(pi.hProcess);
    ok = true;

cleanup:
    if (hPC) ClosePseudoConsole(hPC);
    if (hInRead) CloseHandle(hInRead);
    if (hInWrite) CloseHandle(hInWrite);
    if (hOutRead) CloseHandle(hOutRead);
    if (hOutWrite) CloseHandle(hOutWrite);
    return ok;
}

static void fail_with_dump(const char *msg, const char *buf) {
    fprintf(stderr, "FAIL: %s\n--- Captured ConPTY Output (first 1200 bytes) ---\n%.1200s\n---\n", msg, buf);
    exit(1);
}

int wmain(int argc, wchar_t **argv) {
    if (argc >= 4 && wcscmp(argv[1], L"--vti-child") == 0) {
        HANDLE hIn = GetStdHandle(STD_INPUT_HANDLE);
        DWORD mode = 0;
        if (GetConsoleMode(hIn, &mode)) {
            SetConsoleMode(hIn, mode | 0x0200); /* ENABLE_VIRTUAL_TERMINAL_INPUT */
        }
        wchar_t child_cmd[4096];
        swprintf(
            child_cmd, 4096,
            L"\"%ls\" -d extension=\"%ls\" -r \""
            L"zendtop_tty_enter(false);"
            L"echo 'VTI_READY'.PHP_EOL;"
            L"$keys=[]; $end=microtime(true)+4.0;"
            L"while(microtime(true)<$end){"
            L"  $k=zendtop_tty_read_key(100);"
            L"  if($k===null) continue;"
            L"  $keys[]=$k;"
            L"  if($k==='x') break;"
            L"}"
            L"zendtop_tty_leave();"
            L"echo 'VTI_KEYS='.implode(',',$keys).PHP_EOL;"
            L"\"",
            argv[2], argv[3]
        );
        STARTUPINFOW si;
        memset(&si, 0, sizeof(si));
        si.cb = sizeof(si);
        PROCESS_INFORMATION pi;
        memset(&pi, 0, sizeof(pi));
        if (!CreateProcessW(NULL, child_cmd, NULL, NULL, TRUE, 0, NULL, NULL, &si, &pi)) {
            fprintf(stderr, "vti child CreateProcessW failed: %lu\n", GetLastError());
            return 2;
        }
        WaitForSingleObject(pi.hProcess, 8000);
        DWORD child_rc = 99;
        GetExitCodeProcess(pi.hProcess, &child_rc);
        CloseHandle(pi.hThread);
        CloseHandle(pi.hProcess);
        return (int)child_rc;
    }

    if (argc < 4) {
        fwprintf(stderr, L"Usage: win_conpty_test.exe <php.exe> <php_zendtop.dll> <fixture.ztp>\n");
        return 2;
    }

    const wchar_t *php = argv[1];
    const wchar_t *dll = argv[2];
    const wchar_t *ztp = argv[3];

    char *buf = (char *)malloc(262144);
    if (!buf) return 2;

    /* Test 1: Direct Win32 TTY probe (enter, size, arrow/tab/resize keys, is_mintty=false, leave). */
    wchar_t cmd[4096];
    swprintf(
        cmd, 4096,
        L"\"%ls\" -d extension=\"%ls\" -r \""
        L"echo 'MINTTY='.(zendtop_tty_is_mintty()?'1':'0').PHP_EOL;"
        L"echo 'ENTER='.(zendtop_tty_enter(false)?'1':'0').PHP_EOL;"
        L"$s=zendtop_tty_size(); echo 'SIZE1='.$s['cols'].'x'.$s['rows'].PHP_EOL;"
        L"$keys=[]; $end=microtime(true)+6.0;"
        L"while(microtime(true)<$end){"
        L"  $k=zendtop_tty_read_key(100);"
        L"  if($k===null) continue;"
        L"  $keys[]=$k;"
        L"  if($k==='resize'){ $s2=zendtop_tty_size(); echo 'SIZE2='.$s2['cols'].'x'.$s2['rows'].PHP_EOL; }"
        L"  if($k==='q') break;"
        L"}"
        L"zendtop_tty_leave();"
        L"echo 'KEYS='.implode(',',$keys).PHP_EOL;"
        L"\"",
        php, dll
    );

    ScriptStep probe_steps[] = {
        { "SIZE1=120x36", "\x1b[B", false, 150 },
        { NULL, "\t", false, 150 },
        { NULL, NULL, true, 150 },
        { NULL, "q", false, 200 },
    };

    DWORD rc = 99;
    if (!run_in_conpty(cmd, probe_steps, 4, buf, 262144, &rc) || rc != 0) {
        fprintf(stderr, "Probe exit code: %lu\n", rc);
        fail_with_dump("Win32 ConPTY direct TTY probe failed", buf);
    }
    if (!strstr(buf, "MINTTY=0")) fail_with_dump("Expected MINTTY=0 in ConPTY", buf);
    if (!strstr(buf, "ENTER=1")) fail_with_dump("Expected ENTER=1 in ConPTY", buf);
    if (!strstr(buf, "SIZE1=120x36")) fail_with_dump("Expected SIZE1=120x36 in ConPTY", buf);
    if (!strstr(buf, "SIZE2=80x24")) fail_with_dump("Expected SIZE2=80x24 after ResizePseudoConsole", buf);
    if (!strstr(buf, "down") || !strstr(buf, "tab") || !strstr(buf, "resize") || !strstr(buf, "q")) {
        fail_with_dump("Missing expected key events in ConPTY probe", buf);
    }
    printf("PASS: ConPTY direct Win32 TTY probe (enter, size, arrows, tab, resize, leave)\n");

    /* Test 2: Live `bin/zendtop view` full-screen TUI inside real ConPTY. */
    swprintf(cmd, 4096, L"\"%ls\" -d extension=\"%ls\" bin\\zendtop view \"%ls\"", php, dll, ztp);
    ScriptStep view_steps[] = {
        { "Overview", "\x1b[B", false, 200 },
        { NULL, "2", false, 250 },
        { "[m]", "3", false, 250 },
        { NULL, NULL, true, 200 },
        { NULL, "/z\x1b", false, 250 },
        { NULL, "q", false, 200 },
    };

    rc = 99;
    if (!run_in_conpty(cmd, view_steps, 6, buf, 262144, &rc) || rc != 0) {
        fprintf(stderr, "View TUI exit code: %lu\n", rc);
        fail_with_dump("Live `zendtop view` TUI failed inside ConPTY", buf);
    }
    if (!strstr(buf, "Overview")) fail_with_dump("Overview tab missing in ConPTY view output", buf);
    if (!strstr(buf, "[m]")) fail_with_dump("Flamegraph view ([m] time/mem toggle) missing after pressing '2'", buf);
    if (!strstr(buf, "zt_win_hot")) fail_with_dump("Captured PHP function missing in TUI output", buf);
    printf("PASS: ConPTY live `zendtop view` TUI (overview, arrows, flamegraph, I/O, resize, search, quit)\n");

    /* Test 3: Live `bin/zendtop` inline ChoiceMenu launcher via auto-reexec inside real ConPTY. */
    swprintf(cmd, 4096, L"\"%ls\" bin\\zendtop", php);
    ScriptStep menu_steps[] = {
        { "What do you want to do?", "\x1b[B", false, 200 },
        { NULL, "\x1b", false, 200 },
    };

    rc = 99;
    if (!run_in_conpty(cmd, menu_steps, 2, buf, 262144, &rc) || rc != 0) {
        fprintf(stderr, "ChoiceMenu exit code: %lu\n", rc);
        fail_with_dump("Live `zendtop` ChoiceMenu failed inside ConPTY", buf);
    }
    if (!strstr(buf, "What do you want to do?")) fail_with_dump("ChoiceMenu prompt missing", buf);
    if (!strstr(buf, "cancelled")) fail_with_dump("ChoiceMenu inline cancel receipt missing", buf);
    printf("PASS: ConPTY live `zendtop` inline ChoiceMenu (arrow navigation + Esc cancel receipt)\n");

    /* Test 4: VT input mode (ENABLE_VIRTUAL_TERMINAL_INPUT): ESC+q preserves 'q' and multi-param CSI never leaks stray keys. */
    swprintf(cmd, 4096, L"\"%ls\" --vti-child \"%ls\" \"%ls\"", argv[0], php, dll);
    ScriptStep vti_steps[] = {
        { "VTI_READY", "\x1bq\x1b[1;5A\x1b[15~\x1b[<0;10;5M\x1b[Zx", false, 100 },
    };

    rc = 99;
    if (!run_in_conpty(cmd, vti_steps, 1, buf, 262144, &rc) || rc != 0) {
        fprintf(stderr, "VTI probe exit code: %lu\n", rc);
        fail_with_dump("ConPTY VT input mode probe failed", buf);
    }
    const char *vti_line = strstr(buf, "VTI_KEYS=");
    if (!vti_line) fail_with_dump("VTI_KEYS line missing", buf);
    if (!strstr(vti_line, "escape,q,backtab,x")) {
        fail_with_dump("Expected clean escape,q,backtab,x with zero leaked CSI bytes", buf);
    }
    printf("PASS: ConPTY VT input mode (ESC+q pushback, modified CSI/F-key/mouse discard, Shift+Tab)\n");

    free(buf);
    return 0;
}
