<?php
// Numeric throttle limits have unique route prefixes: polling must not consume unrelated write/security quotas.
use Illuminate\Support\Facades\Route;use App\Http\Controllers\Crm;use App\Http\Controllers\ChatController;use App\Http\Controllers\ProfilePhotoController;use App\Http\Controllers\SecurityController;use App\Http\Controllers\SystemController;
// A preflight marker only exists in deliberately configured local load-test copies.
if(config('crm.load_test',false)&&app()->environment(['local','testing']))Route::get('/api/load-test/ready',function(\Illuminate\Http\Request $request){
    abort_unless(\App\Services\LoadTestGuard::allowed()&&in_array($request->ip(),['127.0.0.1','::1'],true),404);
    return response()->json(['crm_load_test'=>true])->header('Cache-Control','no-store');
})->middleware('throttle:10,1,crm-load-test-ready:');
Route::prefix('api')->group(function(){Route::get('/me',[Crm::class,'me']);Route::post('/login',[Crm::class,'login'])->middleware('throttle:crm-login');Route::post('/login/verify',[SecurityController::class,'challenge'])->middleware('throttle:crm-mfa');Route::post('/logout',[Crm::class,'logout']);Route::get('/invite/{token}',[Crm::class,'inviteInfo'])->middleware('throttle:20,1,crm-get-invite-token:');Route::post('/invite/{token}',[Crm::class,'activate'])->middleware('throttle:6,1,crm-post-invite-token:');Route::post('/forgot',[Crm::class,'forgot'])->middleware('throttle:crm-forgot');Route::post('/reset',[Crm::class,'reset'])->middleware('throttle:5,1,crm-post-reset:');Route::middleware(['auth',\App\Http\Middleware\IncrementalRead::class])->group(function(){Route::get('/policies',[\App\Http\Controllers\WorkspacePolicyController::class,'index'])->middleware('throttle:30,1,crm-get-policies:');
Route::get('/policies/department',[\App\Http\Controllers\WorkspacePolicyController::class,'departmentRead'])->middleware('throttle:30,1,crm-get-policies-department:');
Route::put('/policies/department',[\App\Http\Controllers\WorkspacePolicyController::class,'departmentSave'])->middleware('throttle:15,1,crm-put-policies-department:');
Route::get('/policies/audit',[\App\Http\Controllers\WorkspacePolicyController::class,'audit'])->middleware('throttle:30,1,crm-get-policies-audit:');
Route::post('/policies/bulk',[\App\Http\Controllers\WorkspacePolicyController::class,'bulk'])->middleware('throttle:5,1,crm-post-policies-bulk:');
Route::put('/policies/{scope}',[\App\Http\Controllers\WorkspacePolicyController::class,'save'])->whereIn('scope',['communication','global'])->middleware('throttle:15,1,crm-put-policies-scope:');
Route::get('/permissions',[\App\Http\Controllers\WorkspacePermissionController::class,'index'])->middleware('throttle:30,1,crm-get-permissions:');
Route::put('/permissions/roles/{role}',[\App\Http\Controllers\WorkspacePermissionController::class,'saveRole'])->middleware('throttle:20,1,crm-put-permissions-roles-role:');
Route::get('/permissions/people',[\App\Http\Controllers\WorkspacePermissionController::class,'people'])->middleware('throttle:30,1,crm-get-permissions-people:');
Route::get('/permissions/users/{person}',[\App\Http\Controllers\WorkspacePermissionController::class,'show'])->middleware('throttle:30,1,crm-get-permissions-users-person:');
Route::put('/permissions/users/{person}',[\App\Http\Controllers\WorkspacePermissionController::class,'saveUser'])->middleware('throttle:20,1,crm-put-permissions-users-person:');
Route::get('/message-notifications',[\App\Http\Controllers\MessageNotificationController::class,'index'])->middleware('crm.permission:messenger.access')->middleware('throttle:crm-message-alerts');
Route::get('/calls/history',[\App\Http\Controllers\CallHistoryController::class,'index'])->middleware('crm.permission:calls.history')->middleware('throttle:30,1,crm-get-calls-history:');
Route::get('/calls/ice',[\App\Http\Controllers\CallController::class,'ice'])->middleware('throttle:crm-call-ice');
Route::post('/calls/start',[\App\Http\Controllers\CallController::class,'start'])->middleware('throttle:crm-call-start');
Route::post('/calls/poll',[\App\Http\Controllers\CallController::class,'poll'])->middleware('throttle:crm-call-poll');
Route::post('/calls/{id}/action',[\App\Http\Controllers\CallController::class,'action'])->whereUuid('id')->middleware('throttle:crm-call-action');
Route::get('/security/sessions',[SecurityController::class,'sessions'])->middleware('throttle:30,1,crm-get-security-sessions:');
Route::post('/security/revoke-others',[SecurityController::class,'revokeOthers'])->middleware('throttle:5,1,crm-post-security-revoke-others:');
Route::post('/security/2fa/start',[SecurityController::class,'start'])->middleware('throttle:5,1,crm-post-security-2fa-start:');
Route::post('/security/2fa/enable',[SecurityController::class,'enable'])->middleware('throttle:6,1,crm-post-security-2fa-enable:');
Route::post('/security/2fa/disable',[SecurityController::class,'disable'])->middleware('throttle:6,1,crm-post-security-2fa-disable:');
Route::post('/people/{p}/revoke-sessions',[SecurityController::class,'revokePerson'])->middleware('crm.permission:people.revoke')->middleware('throttle:10,1,crm-post-people-p-revoke-sessions:');
Route::get('/system/health',[SystemController::class,'health'])->middleware('throttle:10,1,crm-get-system-health:');
Route::get('/dashboard/chat-users',[\App\Http\Controllers\DashboardChatController::class,'users'])->middleware('throttle:30,1,crm-get-dashboard-chat-users:');
Route::get('/dashboard/chat-conversations',[\App\Http\Controllers\DashboardChatController::class,'conversations'])->middleware('throttle:30,1,crm-get-dashboard-chat-conversations:');
Route::post('/people/bulk-delete',[\App\Http\Controllers\UserArchiveController::class,'bulk'])->middleware('throttle:10,1,crm-post-people-bulk-delete:');
Route::delete('/people/{p}',[\App\Http\Controllers\UserArchiveController::class,'destroy'])->middleware('throttle:20,1,crm-delete-people-p:');
Route::post('/people/{p}/restore',[\App\Http\Controllers\UserArchiveController::class,'restore'])->middleware('throttle:20,1,crm-post-people-p-restore:');
Route::get('/dashboard/analytics',[\App\Http\Controllers\DashboardController::class,'index'])->middleware('throttle:15,1,crm-get-dashboard-analytics:');Route::get('/stats',[Crm::class,'stats']);Route::post('/workspace/sync',[Crm::class,'sync'])->middleware('throttle:60,1,crm-post-workspace-sync:');Route::get('/people',[Crm::class,'people'])->middleware('crm.permission:people.view');Route::post('/people',[Crm::class,'create'])->middleware('crm.permission:people.invite')->middleware('throttle:20,1,crm-post-people:');Route::patch('/people/{p}',[Crm::class,'update'])->middleware('crm.permission:people.view');Route::post('/people/{p}/resend',[Crm::class,'resend'])->middleware('crm.permission:people.resend')->middleware('throttle:10,1,crm-post-people-p-resend:');Route::patch('/profile',[Crm::class,'profile'])->middleware('crm.permission:profile.edit');
Route::post('/profile/photo',[ProfilePhotoController::class,'store'])->middleware('crm.permission:profile.photo')->middleware('throttle:profile-photo-write');
Route::delete('/profile/photo',[ProfilePhotoController::class,'destroy'])->middleware('crm.permission:profile.photo')->middleware('throttle:profile-photo-write');
Route::get('/profile-photos/{p}/{version}',[ProfilePhotoController::class,'show'])->where('version','[a-f0-9-]{36}\.(?:jpg|png|webp)')->name('profile-photo.show');
Route::post('/password',[Crm::class,'password'])->middleware('throttle:5,1,crm-post-password:');Route::get('/contacts',[ChatController::class,'contacts'])->middleware('crm.permission:messenger.access')->middleware('throttle:chat-read');Route::post('/heartbeat',[ChatController::class,'heartbeat'])->middleware('throttle:chat-actions');Route::get('/chat/{p}',[ChatController::class,'messages'])->middleware('crm.permission:messenger.access')->middleware('throttle:chat-read');
Route::get('/chat/{p}/history',[ChatController::class,'history'])->middleware('crm.permission:messenger.access')->middleware('throttle:chat-read');
Route::post('/chat/{p}/sync',[ChatController::class,'sync'])->middleware('crm.permission:messenger.access')->middleware('throttle:chat-read');
Route::get('/chat/{p}/media',[ChatController::class,'media'])->middleware('crm.permission:chat.download')->middleware('throttle:chat-read');
Route::get('/chat/{p}/search',[ChatController::class,'search'])->middleware('crm.permission:chat.search')->middleware('throttle:chat-read');
Route::patch('/chat/{p}/messages/{m}',[ChatController::class,'edit'])->middleware('crm.permission:chat.edit')->middleware('throttle:chat-actions');
Route::delete('/chat/{p}/messages/{m}',[ChatController::class,'remove'])->middleware('crm.permission:chat.delete')->middleware('throttle:chat-actions');
Route::put('/chat/{p}/messages/{m}/reaction',[ChatController::class,'reaction'])->middleware('crm.permission:chat.react')->middleware('throttle:chat-actions');
Route::post('/chat/{p}',[ChatController::class,'send'])->middleware('crm.permission:chat.send')->middleware('throttle:messages');Route::post('/chat/{p}/read',[ChatController::class,'receipt'])->middleware('crm.permission:messenger.access')->middleware('throttle:chat-actions');Route::post('/chat/{p}/typing',[ChatController::class,'typing'])->middleware('crm.permission:chat.send')->middleware('throttle:60,1,crm-post-chat-p-typing:');Route::get('/chat/{p}/typing',[ChatController::class,'typingStatus'])->middleware('crm.permission:messenger.access')->middleware('throttle:chat-read');Route::get('/attachments/{m}',[ChatController::class,'attachment'])->middleware('crm.permission:chat.download')->middleware('throttle:chat-files');Route::get('/logs',[Crm::class,'logs']);});});
Route::view('/','app')->name('login');Route::view('/activate/{token}','app');Route::view('/reset-password','app');

// Only known UI routes serve the React shell. Never use a broad catch-all that
// can swallow /api, broadcasting, private files or real 404 responses.
// The shell contains no user data; the API retains its existing auth/role checks.
Route::view('/forgot-password','app')->name('password.request');
Route::view('/dashboard','app')->name('workspace.dashboard');
Route::view('/people','app')->name('workspace.people');
Route::view('/messenger','app')->name('workspace.messenger');
Route::view('/profile','app')->name('workspace.profile');
Route::view('/security','app')->name('workspace.security');
Route::view('/activity-logs','app')->name('workspace.activity-logs');
Route::view('/system-health','app')->name('workspace.system-health');

Route::view('/call-history','app')->name('workspace.call-history');

Route::view('/permissions','app')->name('workspace.permissions');

// Independent attendance module; existing chat and account routes are unchanged.
Route::view('/live-workforce','app')->name('workspace.live-workforce');
Route::view('/attendance','app')->name('workspace.attendance');
Route::view('/leave','app')->name('workspace.leave');
Route::view('/overtime','app')->name('workspace.overtime');
Route::prefix('api/workforce')->middleware(['auth',\App\Http\Middleware\IncrementalRead::class])->group(function(){
    $c=\App\Http\Controllers\AttendanceController::class;
    Route::get('/timezones',[$c,'timezones'])->middleware('throttle:60,1,crm-workforce-timezones:');
    Route::get('/schedule/{person}',[$c,'schedule'])->middleware('throttle:60,1,crm-workforce-get-schedule-person:');
    Route::put('/schedule/{person}',[$c,'assign'])->middleware('throttle:20,1,crm-workforce-put-schedule-person:');
    Route::get('/state',[$c,'state'])->middleware('throttle:60,1,crm-workforce-get-state:');
    Route::post('/action',[$c,'action'])->middleware('throttle:30,1,crm-workforce-post-action:');
    Route::get('/attendance',[$c,'records'])->middleware('throttle:60,1,crm-workforce-get-attendance:');
    Route::get('/leave',[$c,'leaves'])->middleware('throttle:60,1,crm-workforce-get-leave:');
    Route::post('/leave',[$c,'requestLeave'])->middleware('throttle:15,1,crm-workforce-post-leave:');
    Route::post('/leave/{id}/review',[$c,'reviewLeave'])->whereNumber('id')->middleware('throttle:30,1,crm-workforce-post-leave-id-review:');
    Route::post('/leave/{id}/cancel',[$c,'cancelLeave'])->whereNumber('id')->middleware('throttle:20,1,crm-workforce-post-leave-id-cancel:');
    Route::get('/overtime/{id}/history',[$c,'overtimeHistory'])->whereNumber('id')->middleware('throttle:30,1,crm-workforce-get-overtime-id-history:');
    Route::post('/overtime/{id}/verify',[$c,'verifyOvertime'])->whereNumber('id')->middleware('throttle:30,1,crm-workforce-post-overtime-id-verify:');
    Route::post('/overtime/{id}/review',[$c,'reviewOvertime'])->whereNumber('id')->middleware('throttle:30,1,crm-workforce-post-overtime-id-review:');
    Route::get('/attendance/export',[$c,'export'])->middleware('throttle:5,1,crm-workforce-get-attendance-export:');
    Route::post('/leave/{id}/cancel-approved',[$c,'cancelApproved'])->whereNumber('id')->middleware('throttle:20,1,crm-workforce-post-leave-id-cancel-approved:');
    $a=\App\Http\Controllers\WorkforceAdminController::class;
    Route::get('/settings',[$a,'settings'])->middleware('throttle:30,1,crm-workforce-get-settings:');
    Route::put('/settings',[$a,'saveSettings'])->middleware('throttle:10,1,crm-workforce-put-settings:');
    Route::post('/holidays',[$a,'holiday'])->middleware('throttle:10,1,crm-workforce-post-holidays:');
    Route::delete('/holidays/{date}',[$a,'removeHoliday'])->middleware('throttle:10,1,crm-workforce-delete-holidays-date:');
    Route::get('/balance',[$a,'balance'])->middleware('throttle:30,1,crm-workforce-get-balance:');
    Route::get('/notifications',[$a,'notifications'])->middleware('throttle:30,1,crm-workforce-get-notifications:');
    Route::post('/notifications/read',[$a,'readNotifications'])->middleware('throttle:20,1,crm-workforce-post-notifications-read:');
    Route::get('/live',[$a,'live'])->middleware('throttle:30,1,crm-workforce-get-live:');
    Route::post('/attendance/correct',[$a,'correction'])->middleware('throttle:20,1,crm-workforce-post-attendance-correct:');
    Route::get('/attendance/correction-context',[$a,'correctionContext'])->middleware('throttle:30,1,crm-workforce-get-attendance-correction-context:');
    Route::get('/attendance/{id}/corrections',[$a,'correctionHistory'])->whereNumber('id')->middleware('throttle:20,1,crm-workforce-get-attendance-id-corrections:');
    Route::post('/month',[$a,'closeMonth'])->middleware('throttle:10,1,crm-workforce-post-month:');
});
