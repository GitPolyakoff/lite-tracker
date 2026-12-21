#define WIN32_LEAN_AND_MEAN
#include <windows.h>
#include <winhttp.h>
#include <bcrypt.h>
#include <cstdio>
#include <cstdlib>
#include <climits>
#include <cstddef>
#include <ctime>
#include <cstring>
#include <cstdarg>
#include <scssdk_telemetry.h>
#include "config.h"

using U = unsigned long long;
struct Job {
    char id[33], cargo[128], origin[128], dest[128], company[128], target[128];
    unsigned deadline, seq, state, ack;
    U start, updated;
    double km;
    char brand[128]{}, model[128]{};
    int speed=-1, peak=-1, mass=-1, damage=-1, truck=-1, trailer=-1;
    double fuel=-1;
    long long price=-1, payout=LLONG_MIN;
    char cargoName[256]{};
};
static_assert(offsetof(Job,cargoName)==1024);
static char brand[128],model[128],persona[128];
static float tank=-1;
static const char* sensors[]={"truck.speed","truck.fuel.amount","job.cargo.damage",
    "truck.wear.engine","truck.wear.transmission","truck.wear.cabin","truck.wear.chassis","truck.wear.wheels",
    "trailer.wear.body","trailer.wear.chassis","trailer.wear.wheels"};
static float readings[11];
static void resetSensors() {
    for(auto& x:readings) x=-1;
    tank=-1;
    brand[0]=model[0]=0;
}
static int percent(float value) {
    return value>=0 && value<=1 ? int(value*10000+0.5f) : -1;
}
static int wear(int first,int last) {
    int result=-1;
    for(int i=first;i<=last;i++) result=max(result,percent(readings[i]));
    return result;
}
static SCSAPI_VOID sensor(scs_string_t,scs_u32_t,const scs_value_t* v,scs_context_t ctx) {
    auto& x=*static_cast<float*>(ctx);
    x=v?v->value_float.value:-1;
    if(v && &x==readings && x<0) x=-x;
}
static Job job;
static wchar_t folder[512], logfile[600], dir[600];
static char key[33];
static U steam, lastSave;
static HANDLE stop, wake, thread;
static SRWLOCK disk = SRWLOCK_INIT, logs = SRWLOCK_INIT;
static float previous = -1;
static bool driving, present, loaded, coupled;
static scs_log_t gameLog;
extern "C" IMAGE_DOS_HEADER __ImageBase;

struct Line { scs_log_type_t type; char text[544]; };
static Line pending[32];
static unsigned head, count;
static DWORD sdkThread;
static SRWLOCK consoleLock=SRWLOCK_INIT;

static void flushConsole() {
    if(!gameLog || GetCurrentThreadId()!=sdkThread) return;
    for(unsigned i=0;i<32;++i) {
        if(!TryAcquireSRWLockExclusive(&consoleLock)) return;
        if(!count){ReleaseSRWLockExclusive(&consoleLock);return;}
        Line line=pending[head];
        head=(head+1)%32;
        --count;
        ReleaseSRWLockExclusive(&consoleLock);
        gameLog(line.type,line.text);
    }
}

static void report(scs_log_type_t type,const char* fmt, ...) {
    char msg[512];
    va_list args;
    va_start(args,fmt);
    vsnprintf(msg,sizeof msg,fmt,args);
    va_end(args);
    SYSTEMTIME t;
    GetLocalTime(&t);
    AcquireSRWLockExclusive(&logs);
    FILE* f = _wfopen(logfile,L"ab");
    if (f) {
        fprintf(f,"%04u-%02u-%02u %02u:%02u:%02u %s\r\n",t.wYear,t.wMonth,t.wDay,t.wHour,t.wMinute,t.wSecond,msg);
        if (ftell(f)>1048576) {
            fclose(f);
            wchar_t old[640];
            swprintf_s(old,L"%s.old",logfile);
            MoveFileExW(logfile,old,MOVEFILE_REPLACE_EXISTING);
        } else fclose(f);
    }
    ReleaseSRWLockExclusive(&logs);
    if(!gameLog) return;
    Line line{type};
    snprintf(line.text,sizeof line.text,"[LiteTracker] %s",msg);
    if(GetCurrentThreadId()==sdkThread) {
        flushConsole();
        gameLog(type,line.text);
    } else {
        AcquireSRWLockExclusive(&consoleLock);
        if(count==32){head=(head+1)%32;--count;}
        pending[(head+count++)%32]=line;
        ReleaseSRWLockExclusive(&consoleLock);
    }
}
#define note(...) report(SCS_LOG_TYPE_message,__VA_ARGS__)
#define warn(...) report(SCS_LOG_TYPE_warning,__VA_ARGS__)
#define failure(...) report(SCS_LOG_TYPE_error,__VA_ARGS__)
static bool randomId(char* out) {
    unsigned char b[16];
    if (BCryptGenRandom(nullptr,b,16,BCRYPT_USE_SYSTEM_PREFERRED_RNG)) return false;
    for(int i=0;i<16;i++) sprintf_s(out+i*2,3,"%02x",b[i]);
    return true;
}
static bool writeFile(const wchar_t* path,const void* bytes,DWORD size) {
    wchar_t tmp[768];
    swprintf_s(tmp,L"%s.tmp",path);
    HANDLE f=CreateFileW(tmp,GENERIC_WRITE,0,nullptr,CREATE_ALWAYS,FILE_ATTRIBUTE_NORMAL,nullptr);
    DWORD n=0;
    if(f!=INVALID_HANDLE_VALUE) {
        bool ok=WriteFile(f,bytes,size,&n,nullptr)&&n==size;
        CloseHandle(f);
        if(ok && MoveFileExW(tmp,path,MOVEFILE_REPLACE_EXISTING|MOVEFILE_WRITE_THROUGH)) return true;
    }
    failure("storage error %lu",GetLastError());
    return false;
}
static bool readJob(const wchar_t* path,Job& j) {
    FILE* f=_wfopen(path,L"rb");
    if(!f) return false;
    j=Job{};
    size_t bytes=fread(&j,1,sizeof j,f);
    bool ok=bytes==sizeof j || bytes==offsetof(Job,cargoName) || bytes==offsetof(Job,brand);
    fclose(f);
    return ok && !j.cargoName[255] && !j.brand[127] && !j.model[127] && !j.id[32] && strlen(j.id)==32 && !j.origin[127] && !j.dest[127] &&
        !j.cargo[127] && !j.company[127] && !j.target[127] && j.state<=4;
}
static bool save(unsigned state) {
    if(!job.id[0]) return true;
    job.state=state;
    job.updated=time(nullptr);
    ++job.seq;
    wchar_t path[720];
    swprintf_s(path,L"%s\\%S.job",dir,job.id);
    AcquireSRWLockExclusive(&disk);
    bool ok=writeFile(path,&job,sizeof job);
    ReleaseSRWLockExclusive(&disk);
    lastSave=GetTickCount64();
    static const char* labels[]={"accepted","loaded","delivered","cancelled","interrupted"};
    report(ok?SCS_LOG_TYPE_message:SCS_LOG_TYPE_error,"job %.8s | %s | %.3f km | %s",job.id,labels[state],job.km,ok?"saved":"save failed");
    if(ok && wake) SetEvent(wake);
    return ok;
}
static void hex(char* dst,const char* s) {
    while(*s) {
        sprintf_s(dst,3,"%02x",(unsigned char)*s++);
        dst+=2;
    }
    *dst=0;
}
static int encode(const Job& j,char (&body)[6144]) {
    char a[256],b[256],c[256],d[256],e[256],name[512];
    hex(name,j.cargoName);
    hex(a,j.origin); hex(b,j.dest); hex(c,j.cargo);
    hex(d,j.brand); hex(e,j.model);
    return sprintf_s(body,"steam=%llu&key=%s&id=%s&seq=%u&state=%u&start=%llu&updated=%llu&meters=%llu&origin=%s&dest=%s&cargo=%s&cargo_name=%s"
        "&brand=%s&model=%s&speed=%d&peak=%d&mass=%d&fuel=%lld&damage=%d&truck=%d&trailer=%d&price=%lld&payout=%lld",
        steam,key,j.id,j.seq,j.state,j.start,j.updated,U(j.km*1000+0.5),a,b,c,name,d,e,j.speed,j.peak,j.mass,
        j.fuel<0?-1LL:static_cast<long long>(j.fuel*1000+0.5),j.damage,j.truck,j.trailer,j.price,j.payout);
}

static bool routeFailure(DWORD status) {
    return !status || status == 408 || status >= 500 || (status >= 200 && status < 400 && status != 204);
}

static DWORD requestHub(const wchar_t* server, char* body, DWORD len, bool auth) {
    bool check = !body;
    HINTERNET h=WinHttpOpen(L"LiteTracker",WINHTTP_ACCESS_TYPE_AUTOMATIC_PROXY,nullptr,nullptr,0);
    if(h) WinHttpSetTimeouts(h,5000,7000,10000,auth?25000:15000);
    auto conn=h?WinHttpConnect(h,server,443,0):nullptr;
    auto r=conn?WinHttpOpenRequest(conn,check?L"GET":L"POST",endpoint,nullptr,nullptr,nullptr,WINHTTP_FLAG_SECURE):nullptr;
    DWORD no=WINHTTP_DISABLE_REDIRECTS|WINHTTP_DISABLE_COOKIES,status=0,n=sizeof status;
    const char* stage = "request setup";
    bool ok = r && WinHttpSetOption(r,WINHTTP_OPTION_DISABLE_FEATURE,&no,sizeof no);
    if (ok) {
        stage = "connect/TLS/send";
        ok = WinHttpSendRequest(r,check?nullptr:L"Content-Type: application/x-www-form-urlencoded\r\n",check?0:DWORD(-1),body,len,len,0);
    }
    if (ok) {
        stage = "waiting for HTTP response";
        ok = WinHttpReceiveResponse(r,nullptr) &&
            WinHttpQueryHeaders(r,WINHTTP_QUERY_STATUS_CODE|WINHTTP_QUERY_FLAG_NUMBER,nullptr,&status,&n,nullptr);
    }
    if (!ok) {
        DWORD err=GetLastError();
        warn("%ls %s WinHTTP %lu %s; queued",server,stage,err,err==12007?"DNS":err==12002?"timeout":err==12175?"TLS":"network / check VPN");
        status=0;
    } else if (server == backupHost) {
        wchar_t value[8]{};
        DWORD size=sizeof value;
        if (!WinHttpQueryHeaders(r,WINHTTP_QUERY_CUSTOM,L"X-LiteTracker-Origin",value,&size,nullptr) || wcscmp(value,L"1")) {
            warn("Mirror HTTP %lu without hub marker; check /health",status);
            status=0;
        }
    }
    if (r && auth && status && status != 204) {
        wchar_t reason[80]{};
        DWORD size=sizeof reason;
        if (WinHttpQueryHeaders(r,WINHTTP_QUERY_CUSTOM,L"X-LiteTracker-Auth",reason,&size,nullptr)) {
            warn("Steam verification: %ls",reason);
        } else warn("Steam verification: no diagnostic header; check hub deployment");
    }
    if(r) WinHttpCloseHandle(r);
    if(conn) WinHttpCloseHandle(conn);
    if(h) WinHttpCloseHandle(h);
    return status;
}

static U alternateUntil;
static bool mirrorVerified;
static char identity[33];
#if defined(LITETRACKER_GENERIC_TICKET) && LITETRACKER_GENERIC_TICKET
static constexpr bool genericTicket = true;
#else
static constexpr bool genericTicket = false;
#endif
static int encodeAuth(char (&body)[6144], const char* auth, const char* nick) {
    if (genericTicket) return sprintf_s(body,"steam=%llu&key=%s&binding=generic&ticket=%s&persona=%s",steam,key,auth,nick);
    return sprintf_s(body,"steam=%llu&key=%s&identity=%s&ticket=%s&persona=%s",steam,key,identity,auth,nick);
}
static DWORD sendJob(const Job& j,const char* auth=nullptr) {
    char body[6144],nick[256];
    hex(nick,persona);
    int len=auth?encodeAuth(body,auth,nick):encode(j,body);
    bool available = backupHost[0] && _wcsicmp(host,backupHost);
    bool backup = available && (mirrorFirst != (GetTickCount64() < alternateUntil));
    DWORD status = 0;
    for (int attempt=0; attempt<(available?2:1); ++attempt) {
        if (stop && WaitForSingleObject(stop,0)==WAIT_OBJECT_0) break;
        const wchar_t* server = backup ? backupHost : host;
        if (backup && (auth || !mirrorVerified)) {
            if (requestHub(server,nullptr,0,false)!=405) {
                warn("Mirror not ready; keeping local queue");
                mirrorVerified=false;
                status=0;
                backup=false;
                continue;
            }
            mirrorVerified=true;
        }
        status=requestHub(server,body,len,auth!=nullptr);
        report(status==204?SCS_LOG_TYPE_message:SCS_LOG_TYPE_warning,"%s %s %.8s HTTP %lu %s",
            backup?"mirror":"primary",auth?"Steam authentication":"job",j.id,status,
            status==204?"confirmed":status==403?"access denied":"queued");
        if (status==204) {
            if (backup==mirrorFirst) alternateUntil=0;
            else if (GetTickCount64()>=alternateUntil) alternateUntil=GetTickCount64()+600000;
            break;
        }
        if (!routeFailure(status)) break;
        if (backup) mirrorVerified=false;
        backup=!backup;
    }
    SecureZeroMemory(body,sizeof body);
    return status;
}
static bool makeChallenge(const char* proof,char (&out)[65]) {
    unsigned char hash[32];
    BCRYPT_ALG_HANDLE alg=nullptr;
    if(BCryptOpenAlgorithmProvider(&alg,BCRYPT_SHA256_ALGORITHM,nullptr,0)) return false;
    bool ok=BCryptHash(alg,nullptr,0,(PUCHAR)proof,32,hash,32)==0;
    BCryptCloseAlgorithmProvider(alg,0);
    if(ok) for(int i=0;i<32;i++) sprintf_s(out+i*2,3,"%02x",hash[i]);
    return ok;
}
struct SteamReply {
    unsigned handle;
    int result, length;
    unsigned char data[2560];
};
static void* steamUser;
static unsigned (*issueTicket)(void*,const char*);
static void (*cancelTicket)(void*,unsigned);
static HANDLE ticketReady;
static volatile LONG ticketAction;
static char ticket[5121];
static bool prepareIdentity() {
    char digest[65];
    if (!makeChallenge(key,digest)) return false;
    return strncpy_s(identity,digest,32)==0;
}
static SRWLOCK ticketLock=SRWLOCK_INIT;
struct SteamCallback {
    unsigned char flags=0;
    int id=168;
    unsigned handle=0;
    virtual void Run(void* data) {
        auto r=static_cast<SteamReply*>(data);
        AcquireSRWLockExclusive(&ticketLock);
        if(handle && r && r->handle==handle) {
            if(r->result==1 && r->length>0 && r->length<=2560) {
                for(int i=0;i<r->length;i++) sprintf_s(ticket+i*2,3,"%02x",r->data[i]);
            } else warn("Steam ticket failed: %d",r->result);
            handle=0;
            SetEvent(ticketReady);
        }
        ReleaseSRWLockExclusive(&ticketLock);
    }
    virtual void Run(void* data,bool failed,U) {if(!failed) Run(data);}
    virtual int GetCallbackSizeBytes() {return sizeof(SteamReply);}
};
static SteamCallback callback;
static unsigned activeTicket;
static void (*unregisterSteam)(SteamCallback*);
static bool setupSteam() {
    HMODULE api=GetModuleHandleW(L"steam_api64.dll");
    auto reg=(void(*)(SteamCallback*,int))GetProcAddress(api,"SteamAPI_RegisterCallback");
    unregisterSteam=(void(*)(SteamCallback*))GetProcAddress(api,"SteamAPI_UnregisterCallback");
    issueTicket=(unsigned(*)(void*,const char*))GetProcAddress(api,"SteamAPI_ISteamUser_GetAuthTicketForWebApi");
    cancelTicket=(void(*)(void*,unsigned))GetProcAddress(api,"SteamAPI_ISteamUser_CancelAuthTicket");
    if(!reg||!unregisterSteam||!issueTicket||!cancelTicket||!steamUser||(!genericTicket && !prepareIdentity())) return false;
    if (genericTicket) note("Steam Web API ticket without service identity");
    callback.flags=0;
    callback.handle=0;
    ticketAction=0;
    reg(&callback,168);
    return true;
}
static void processTicket() {
    if(!ticketAction) return;
    LONG action=InterlockedExchange(&ticketAction,0);
    AcquireSRWLockExclusive(&ticketLock);
    callback.handle=0;
    ReleaseSRWLockExclusive(&ticketLock);
    if(activeTicket) cancelTicket(steamUser,activeTicket);
    activeTicket=0;
    if(action==1){
        AcquireSRWLockExclusive(&ticketLock);
        SecureZeroMemory(ticket,sizeof ticket);
        ResetEvent(ticketReady);
        activeTicket=callback.handle=issueTicket(steamUser,genericTicket ? nullptr : identity);
        if(!activeTicket) SetEvent(ticketReady);
        ReleaseSRWLockExclusive(&ticketLock);
    }
}
static DWORD authenticate() {
    HANDLE handles[]={stop,ticketReady};
    ResetEvent(ticketReady);
    InterlockedExchange(&ticketAction,1);
    DWORD result=WaitForMultipleObjects(2,handles,FALSE,30000);
    DWORD status=0;
    if(result==WAIT_OBJECT_0+1 && ticket[0]){
        status=sendJob(Job{},ticket);
        SecureZeroMemory(ticket,sizeof ticket);
    } else if(result!=WAIT_OBJECT_0) warn("Steam ticket unavailable; jobs queued");
    InterlockedExchange(&ticketAction,2);
    return status;
}
static DWORD WINAPI upload(void*) {
    HANDLE events[]={stop,wake};
    DWORD delay=5000;
    U renew=0;
    while(WaitForMultipleObjects(2,events,FALSE,60000)!=WAIT_OBJECT_0) {
        if(!wcscmp(host,L"example.invalid")) {note("set host in config.h; offline");continue;}
        if(GetTickCount64()>=renew) {
            DWORD status=authenticate();
            if(status!=204){
                warn("Hub not authenticated; retry in %lu s",delay/1000);
                if(WaitForSingleObject(stop,delay)==WAIT_OBJECT_0) break;
                delay=delay<60000?delay*2:120000;
                SetEvent(wake);
                continue;
            }
            note("Steam account verified; syncing jobs");
            renew=GetTickCount64()+12ULL*3600000;
            delay=5000;
        }
        wchar_t mask[720],path[720];
        swprintf_s(mask,L"%s\\*.job",dir);
        WIN32_FIND_DATAW data;
        HANDLE it=FindFirstFileW(mask,&data);
        if(it==INVALID_HANDLE_VALUE) continue;
        bool retry=false;
        do {
            if(WaitForSingleObject(stop,0)==WAIT_OBJECT_0) break;
            swprintf_s(path,L"%s\\%s",dir,data.cFileName);
            Job j{};
            AcquireSRWLockShared(&disk);
            bool ok=readJob(path,j);
            ReleaseSRWLockShared(&disk);
            if(!ok){failure("unreadable queue record");continue;}
            if(j.seq==j.ack) continue;
            DWORD code=sendJob(j);
            if(code==204) {
                delay=5000;
                AcquireSRWLockExclusive(&disk);
                Job latest{};
                if(readJob(path,latest) && latest.seq==j.seq) {
                    if(j.state==2||j.state==3) {
                        if(!DeleteFileW(path)) warn("cleanup error %lu",GetLastError());
                    } else {
                        latest.ack=j.seq;
                        writeFile(path,&latest,sizeof latest);
                    }
                }
                ReleaseSRWLockExclusive(&disk);
            } else if(code==403) {
                FindClose(it);
                warn("Session replaced or revoked. Jobs saved locally. Restart ETS2 to authenticate.");
                return 0;
            } else if(code!=422) {retry=true;break;}
        } while(FindNextFileW(it,&data));
        FindClose(it);
        if(retry) {
            warn("retry in %lu s",delay/1000);
            if(WaitForSingleObject(stop,delay)==WAIT_OBJECT_0) break;
            delay=delay<60000?delay*2:120000;
            SetEvent(wake);
        }
    }
    return 0;
}

static bool identify() {
    HMODULE api=GetModuleHandleW(L"steam_api64.dll");
    if(!api) return false;
    persona[0]=0;
    auto nickname=(const char*(*)(void*))GetProcAddress(api,"SteamAPI_ISteamFriends_GetPersonaName");
    for(int v=18;nickname&&v>=17;--v) {
        char name[64];
        sprintf_s(name,"SteamAPI_SteamFriends_v%03d",v);
        auto friends=(void*(*)())GetProcAddress(api,name);
        void* ptr=friends?friends():nullptr;
        const char* nick=ptr?nickname(ptr):nullptr;
        if(nick && *nick && strlen(nick)<128) {strcpy_s(persona,nick);break;}
    }
    auto getId=(U(*)(void*))GetProcAddress(api,"SteamAPI_ISteamUser_GetSteamID");
    if(!getId) return false;
    for(int version=25;version>=20;--version) {
        char name[64];
        sprintf_s(name,"SteamAPI_SteamUser_v%03d",version);
        auto user=(void*(*)())GetProcAddress(api,name);
        void* ptr=user?user():nullptr;
        if(ptr) {
            steamUser=version>=23?ptr:nullptr;
            steam=getId(ptr);
            return (steam>>32)==0x1100001 && (unsigned)steam;
        }
    }
    return false;
}
static bool pickupFragment(const Job& old, const Job& next) {
    return old.state==4 && !old.ack && old.km==0 && old.peak<0 &&
        next.state!=0 && next.km>0 && old.updated==next.start &&
        old.deadline!=next.deadline && old.price==next.price && old.mass==next.mass &&
        !strcmp(old.origin,next.origin) && !strcmp(old.dest,next.dest) &&
        !strcmp(old.cargo,next.cargo) && !strcmp(old.company,next.company) && !strcmp(old.target,next.target);
}

static bool archivePickup(const wchar_t* mask,const wchar_t* file,const Job& old) {
    if (old.state!=4 || old.ack || old.km!=0 || old.peak>=0) return false;
    WIN32_FIND_DATAW data;
    HANDLE it=FindFirstFileW(mask,&data);
    if (it==INVALID_HANDLE_VALUE) return false;
    bool archived=false;
    do {
        wchar_t path[768];
        swprintf_s(path,L"%s\\%s",dir,data.cFileName);
        Job next{};
        if (!readJob(path,next) || !pickupFragment(old,next)) continue;
        swprintf_s(path,L"%s.split",file);
        archived=MoveFileW(file,path)!=0;
        if (archived) note("Archived split pickup %.8s for job %.8s",old.id,next.id);
        else warn("Could not archive split pickup %.8s",old.id);
        break;
    } while (FindNextFileW(it,&data));
    FindClose(it);
    return archived;
}

static void restoreActiveJob() {
    wchar_t file[720];
    wchar_t mask[720];
    swprintf_s(mask,L"%s\\*.job",dir);
    WIN32_FIND_DATAW data;
    HANDLE it=FindFirstFileW(mask,&data);
    if(it!=INVALID_HANDLE_VALUE) {
        do {
            swprintf_s(file,L"%s\\%s",dir,data.cFileName);
            Job j{};
            if(!readJob(file,j) || archivePickup(mask,file,j)) continue;
            if(j.state<2 && j.updated>=job.updated) job=j;
        } while(FindNextFileW(it,&data));
        FindClose(it);
    }
}
static bool storage() {
    swprintf_s(dir,L"%s\\LiteTracker\\%llu",_wgetenv(L"LOCALAPPDATA"),steam);
    wchar_t root[600];
    swprintf_s(root,L"%s\\LiteTracker",_wgetenv(L"LOCALAPPDATA"));
    CreateDirectoryW(root,nullptr);
    if(!CreateDirectoryW(dir,nullptr)&&GetLastError()!=ERROR_ALREADY_EXISTS) return false;
    if(!randomId(key)) return false;
    restoreActiveJob();
    return true;
}
static bool sameContract(const Job& old,const Job& next,bool full) {
    if(!old.id[0] || old.state>=2 || strcmp(old.cargo,next.cargo) ||
       strcmp(old.origin,next.origin) || strcmp(old.dest,next.dest) ||
       strcmp(old.company,next.company) || strcmp(old.target,next.target)) return false;
    if(old.state==0 && full) return true;
    return (old.mass<0 || next.mass<0 || old.mass==next.mass) &&
           (old.price<0 || next.price<0 || old.price==next.price);
}
static void config(const scs_named_value_t* a) {
    tank=-1;
    previous=-1;
    Job next{};
    bool full=false;
    for(;a->name;++a) {
        auto& v=a->value;
        if(v.type==SCS_VALUE_TYPE_string) {
            auto s=v.value_string.value;
            if(!s) continue;
            if(!strcmp(a->name,"cargo")) {
                size_t len=strnlen_s(s,sizeof next.cargoName);
                if(len==sizeof next.cargoName) {
                    --len;
                    while(len && (s[len]&0xc0)==0x80) --len;
                }
                strncpy_s(next.cargoName,s,len);
            }
            if(!strcmp(a->name,"cargo.id")) strncpy_s(next.cargo,s,_TRUNCATE);
            if(!strcmp(a->name,"source.city")) strncpy_s(next.origin,s,_TRUNCATE);
            if(!strcmp(a->name,"destination.city")) strncpy_s(next.dest,s,_TRUNCATE);
            if(!strcmp(a->name,"source.company.id")) strncpy_s(next.company,s,_TRUNCATE);
            if(!strcmp(a->name,"destination.company.id")) strncpy_s(next.target,s,_TRUNCATE);
        }
        if(!strcmp(a->name,"cargo.mass")&&v.type==SCS_VALUE_TYPE_float) next.mass=int(v.value_float.value+0.5f);
        if(!strcmp(a->name,"income")&&v.type==SCS_VALUE_TYPE_u64) next.price=v.value_u64.value;
        if(!strcmp(a->name,"delivery.time")&&v.type==SCS_VALUE_TYPE_u32) next.deadline=v.value_u32.value;
        if(!strcmp(a->name,"cargo.loaded")&&v.type==SCS_VALUE_TYPE_bool) full=v.value_bool.value!=0;
    }
    bool wasPresent=present;
    present=next.cargo[0]!=0;
    loaded=full;
    if(!present) {
        if(wasPresent && job.id[0] && job.state<2) {
            save(job.state);
            note("Job suspended; waiting for resume or outcome");
        }
        return;
    }
    if(!sameContract(job,next,full)) {
        if(job.id[0]&&job.state<2) save(4);
        job=next;
        if(!randomId(job.id)){failure("random generator failed");return;}
        job.start=time(nullptr);
        note("accepted %s %s -> %s",job.cargo,job.origin,job.dest);
    } else note("resumed or updated job");
    if(next.cargoName[0]) strcpy_s(job.cargoName,next.cargoName);
    job.deadline=next.deadline;
    if(next.mass>=0) job.mass=next.mass;
    if(next.price>=0) job.price=next.price;
    if(brand[0]) strcpy_s(job.brand,brand);
    if(model[0]) strcpy_s(job.model,model);
    save(full?1:0);
}
static void sample() {
    if(!present||!driving||!loaded||!coupled){tank=-1;return;}
    if(readings[0]>=0) {
        job.speed=int(readings[0]*3.6+0.5);
        job.peak=max(job.speed,job.peak);
    }
    float now=readings[1];
    if(now>=0) {
        if(job.fuel<0) job.fuel=0;
        if(tank>now && tank-now<=5) job.fuel+=tank-now;
    }
    tank=now;
    int cargo=percent(readings[2]),cab=wear(3,7),tow=wear(8,10);
    if(cargo>=0) job.damage=cargo;
    if(cab>=0) job.truck=cab;
    if(tow>=0) job.trailer=tow;
}
static SCSAPI_VOID eventCallback(scs_event_t event,const void* info,scs_context_t) {
    if(event==SCS_TELEMETRY_EVENT_configuration) {
        auto c=(const scs_telemetry_configuration_t*)info;
        if(!strcmp(c->id,"job")) config(c->attributes);
        if(!strcmp(c->id,"truck")) {
            previous=tank=-1;
            brand[0]=model[0]=0;
            for(auto a=c->attributes;a->name;++a) {
                if(a->value.type!=SCS_VALUE_TYPE_string || !a->value.value_string.value) continue;
                if(!strcmp(a->name,"brand")) strncpy_s(brand,a->value.value_string.value,_TRUNCATE);
                if(!strcmp(a->name,"name")) strncpy_s(model,a->value.value_string.value,_TRUNCATE);
            }
            if(present && (brand[0]||model[0])) {
                strcpy_s(job.brand,brand);
                strcpy_s(job.model,model);
            }
        }
    } else if(event==SCS_TELEMETRY_EVENT_gameplay) {
        auto id=((const scs_telemetry_gameplay_event_t*)info)->id;
        unsigned outcome=!strcmp(id,"job.delivered")?2:!strcmp(id,"job.cancelled")?3:0;
        if(!outcome) return;
        if(outcome==2 && job.id[0]) {
            for(auto a=((const scs_telemetry_gameplay_event_t*)info)->attributes;a->name;++a) {
                if(!strcmp(a->name,"revenue")&&a->value.type==SCS_VALUE_TYPE_s64) job.payout=a->value.value_s64.value;
                if(!strcmp(a->name,"cargo.damage")&&a->value.type==SCS_VALUE_TYPE_float) job.damage=percent(a->value.value_float.value);
            }
        }
        note("%s %s",id,job.id[0]?"":"without known job");
        if(job.id[0] && save(outcome)) job={};
        present=false;
        previous=-1;
    } else if(event==SCS_TELEMETRY_EVENT_frame_end) {
        processTicket();
        flushConsole();
        sample();
        if(present&&driving&&GetTickCount64()-lastSave>=interval) save(job.state);
    } else {
        driving=event==SCS_TELEMETRY_EVENT_started;
        tank=-1;
        previous=-1;
        note(driving?"driving":"paused");
        if(!driving&&present) save(job.state);
    }
}
static SCSAPI_VOID channel(scs_string_t,scs_u32_t,const scs_value_t* v,scs_context_t ctx) {
    if(ctx) {
        coupled=v&&v->value_bool.value;
        tank=-1;
        if(!coupled && present) job.speed=-1;
        note("trailer connected=%d",coupled);
        previous=-1;
        return;
    }
    if(!v||!driving||!present||!loaded||!coupled){previous=-1;return;}
    float now=v->value_float.value;
    if(previous>=0) {
        double delta=double(now)-previous;
        if(delta>=0&&delta<=1) job.km+=delta;
        else warn("odometer jump %.3f ignored",delta);
    }
    previous=now;
}
static scs_result_t fail(const char* msg) {
    failure("%s",msg);
    return SCS_RESULT_generic_error;
}
SCSAPI_RESULT scs_telemetry_init(scs_u32_t version,const scs_telemetry_init_params_t* params) {
    if(version!=SCS_TELEMETRY_VERSION_1_01) return SCS_RESULT_unsupported;
    auto p=static_cast<const scs_telemetry_init_params_v101_t*>(params);
    gameLog=p->common.log;
    sdkThread=GetCurrentThreadId();
    head=count=0;
    if(strcmp(p->common.game_id,"eut2")) return SCS_RESULT_unsupported;
    if(!GetModuleFileNameW((HMODULE)&__ImageBase,folder,512)||!wcsrchr(folder,L'\\')) return SCS_RESULT_generic_error;
    *wcsrchr(folder,L'\\')=0;
    swprintf_s(logfile,L"%s\\LiteTracker.txt",folder);
    FILE* test=_wfopen(logfile,L"ab");
    if(test) fclose(test);
    else {
        if(!_wgetenv(L"LOCALAPPDATA")) return SCS_RESULT_generic_error;
        swprintf_s(logfile,L"%s\\LiteTracker.txt",_wgetenv(L"LOCALAPPDATA"));
        warn("plugins read-only; log in LocalAppData");
    }
    resetSensors();
    note("Startup");
    if(!identify()) return fail("LiteTracker: Steam user unavailable");
    job={}; previous=-1; coupled=present=driving=loaded=false;
    if(!_wgetenv(L"LOCALAPPDATA")||!storage()) return fail("LiteTracker: local storage unavailable");
    note("Steam connected, account ending in %04llu",steam%10000);
    for(unsigned e=2;e<=6;e++)
        if(p->register_for_event(e,eventCallback,nullptr)!=SCS_RESULT_ok) return fail("LiteTracker: event registration failed");
    if(p->register_for_channel("truck.odometer",SCS_U32_NIL,SCS_VALUE_TYPE_float,2,channel,nullptr) ||
       p->register_for_channel("trailer.connected",SCS_U32_NIL,SCS_VALUE_TYPE_bool,2,channel,&coupled))
        return fail("LiteTracker: channel registration failed");
    for(unsigned i=0;i<_countof(sensors);++i)
        if(p->register_for_channel(sensors[i],SCS_U32_NIL,SCS_VALUE_TYPE_float,2,sensor,&readings[i]))
            warn("optional channel unavailable: %s",sensors[i]);
    stop=CreateEventW(nullptr,TRUE,FALSE,nullptr);
    wake=CreateEventW(nullptr,FALSE,TRUE,nullptr);
    ticketReady=CreateEventW(nullptr,TRUE,FALSE,nullptr);
    bool available=stop&&wake&&ticketReady&&setupSteam();
    if(!available) {
        failure("Steam Web API tickets unavailable; recording locally");
        thread=nullptr;
        return SCS_RESULT_ok;
    }
    thread=CreateThread(nullptr,0,upload,nullptr,0,nullptr);
    if(!thread) {
        unregisterSteam(&callback);
        failure("Worker startup failed; recording locally");
        return SCS_RESULT_ok;
    }
    note("Ready | %ls | update every %u s",mirrorFirst && backupHost[0] ? backupHost : host,interval/1000);
    return SCS_RESULT_ok;
}
SCSAPI_VOID scs_telemetry_shutdown() {
    if(job.id[0] && (present||job.state==2||job.state==3)) save(job.state);
    if (stop) SetEvent(stop);
    if(thread){
        WaitForSingleObject(thread,INFINITE);
        InterlockedExchange(&ticketAction,2);
        processTicket();
        unregisterSteam(&callback);
        CloseHandle(thread);
    }
    if(ticketReady) CloseHandle(ticketReady);
    if(stop) CloseHandle(stop);
    if(wake) CloseHandle(wake);
    SecureZeroMemory(key,sizeof key);
    SecureZeroMemory(ticket,sizeof ticket);
    note("shutdown");
    gameLog=nullptr;
}
