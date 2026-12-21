#pragma once
#if __has_include("config.local.h")
#include "config.local.h"
#else
constexpr wchar_t host[] = L"example.invalid";
#endif
constexpr wchar_t endpoint[] = L"/api.php";
constexpr unsigned interval = 30000;

#ifndef LITETRACKER_BACKUP
#define LITETRACKER_BACKUP L""
#endif
constexpr wchar_t backupHost[] = LITETRACKER_BACKUP;
#ifndef LITETRACKER_MIRROR_FIRST
#define LITETRACKER_MIRROR_FIRST 0
#endif
constexpr bool mirrorFirst = LITETRACKER_MIRROR_FIRST != 0;
