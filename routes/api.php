<?php

use App\Http\Controllers\Api\V1\Staff\ClaimController as StaffApiClaimController;
use App\Http\Controllers\Api\V1\Customer\ClaimController as ApiClaimController;
use App\Http\Controllers\Api\V1\Agent\ClaimController as AgentApiClaimController;
use App\Http\Controllers\Api\V1\Staff\WalkInController;
use App\Http\Controllers\Api\V1\Customer\ClaimFormController;
use App\Http\Controllers\Api\V1\Customer\DocumentController;
use App\Http\Controllers\Api\V1\Customer\PolicyController;
use App\Http\Controllers\Api\V1\Auth\CustomerAuthController;
use App\Http\Controllers\Api\V1\Auth\StaffAuthController;
use App\Http\Controllers\Api\V1\Auth\TokenController;
use App\Http\Controllers\Api\V1\Auth\PartnerAuthController;
use App\Http\Controllers\Api\V1\Customer\DraftController;
use App\Http\Controllers\Api\V1\Staff\CommitteeController;
use App\Http\Controllers\Api\V1\Staff\LiabilityGuideController;
use App\Http\Controllers\Api\V1\Staff\SurveyController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    Route::prefix('auth')->group(function () {
        Route::middleware('throttle:api-auth')->group(function () {
            Route::post('customer/request-otp', [CustomerAuthController::class, 'requestOtp']);
            Route::post('customer/verify-otp', [CustomerAuthController::class, 'verifyOtp']);
            Route::post('customer/select-profile', [CustomerAuthController::class, 'selectProfile']);
            Route::post('staff/login', [StaffAuthController::class, 'login']);
        });

        Route::post('partner/token', [PartnerAuthController::class, 'token'])->middleware('throttle:partner-token');

        Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
            Route::get('me', [TokenController::class, 'me']);
            Route::post('logout', [TokenController::class, 'logout']);
        });
    });

    Route::middleware(['auth:sanctum', 'api.actor:customer', 'throttle:api'])->group(function () {
        Route::get('policies', [PolicyController::class, 'index']);
        Route::get('policies/{policy}', [PolicyController::class, 'show'])->whereNumber('policy');

        Route::get('claim-forms', [ClaimFormController::class, 'index']);
        Route::get('claim-forms/{type}', [ClaimFormController::class, 'show']);

        Route::get('claims', [ApiClaimController::class, 'index']);
        Route::get('claims/{claim}', [ApiClaimController::class, 'show'])->whereNumber('claim')->name('api.v1.claims.show');
        Route::get('documents/{document}', [DocumentController::class, 'show'])->whereNumber('document')->name('api.v1.documents.show');

        Route::get('drafts', [DraftController::class, 'index']);
        Route::get('drafts/{draft}', [DraftController::class, 'show'])->whereNumber('draft');
        Route::get('drafts/{draft}/documents/{document}', [DraftController::class, 'showDocument'])->whereNumber('draft')->whereNumber('document')->name('api.v1.drafts.documents.show');

        Route::middleware('throttle:api-writes')->group(function () {
            Route::post('claims', [ApiClaimController::class, 'store'])->name('api.v1.claims.store');
            Route::post('claims/{claim}/documents', [ApiClaimController::class, 'uploadDocuments'])->whereNumber('claim');
            Route::post('claims/{claim}/respond-info', [ApiClaimController::class, 'respondInfo'])->whereNumber('claim');
            Route::post('claims/{claim}/cancel', [ApiClaimController::class, 'cancel'])->whereNumber('claim');

            Route::put('claims/{claim}', [ApiClaimController::class, 'update'])->whereNumber('claim')->name('api.v1.claims.update');
            Route::delete('claims/{claim}/documents/{document}', [ApiClaimController::class, 'destroyDocument'])->whereNumber('claim')->whereNumber('document');

            Route::post('drafts', [DraftController::class, 'store']);
            Route::delete('drafts/{draft}', [DraftController::class, 'destroy'])->whereNumber('draft');
            Route::post('drafts/{draft}/documents', [DraftController::class, 'uploadDocuments'])->whereNumber('draft');
            Route::delete('drafts/{draft}/documents/{document}', [DraftController::class, 'destroyDocument'])->whereNumber('draft')->whereNumber('document');
            Route::post('drafts/{draft}/submit', [ApiClaimController::class, 'submitDraft'])->whereNumber('draft')->name('api.v1.drafts.submit');
        });
    });

    Route::prefix('staff')->middleware(['auth:sanctum', 'api.actor:staff', 'throttle:api'])->group(function () {
        Route::get('claims', [StaffApiClaimController::class, 'index']);
        Route::get('claims/{claim}', [StaffApiClaimController::class, 'show'])->whereNumber('claim')->name('api.v1.staff.claims.show');
        Route::get('documents/{document}', [StaffApiClaimController::class, 'document'])->whereNumber('document')->name('api.v1.staff.documents.show');

        Route::middleware('api.feature:staff_filing')->group(function () {
            Route::get('customers', [WalkInController::class, 'customers']);
            Route::get('customers/{customer}/policies', [WalkInController::class, 'policies'])->whereNumber('customer');
        });

        Route::middleware('api.feature:surveyor')->prefix('survey')->group(function () {
            Route::get('claims', [SurveyController::class, 'index']);
            Route::get('claims/mine', [SurveyController::class, 'mine']);
            Route::get('claims/{claim}', [SurveyController::class, 'show'])->whereNumber('claim');
        });

        Route::middleware('api.feature:liability_guide')->get('claims/{claim}/liability-guide', [LiabilityGuideController::class, 'show'])->whereNumber('claim');

        Route::middleware('api.feature:committee')->prefix('committee')->group(function () {
            Route::get('claims', [CommitteeController::class, 'index']);
            Route::get('claims/{claim}', [CommitteeController::class, 'show'])->whereNumber('claim');
        });

        Route::middleware('throttle:api-writes')->group(function () {
            Route::post('claims', [WalkInController::class, 'store'])->middleware('api.feature:staff_filing')->name('api.v1.staff.claims.store');
            
            Route::post('claims/{claim}/process', [StaffApiClaimController::class, 'process'])->whereNumber('claim');
            Route::post('claims/{claim}/assign', [StaffApiClaimController::class, 'assign'])->whereNumber('claim');
            Route::put('claims/{claim}/form-data', [StaffApiClaimController::class, 'updateFormData'])->whereNumber('claim');
            Route::post('claims/{claim}/documents', [StaffApiClaimController::class, 'uploadDocuments'])->whereNumber('claim');
            Route::post('claims/{claim}/request-info', [StaffApiClaimController::class, 'requestInfo'])->whereNumber('claim');
            Route::post('claims/{claim}/send-to-survey', [StaffApiClaimController::class, 'sendToSurvey'])->whereNumber('claim');
            Route::post('claims/{claim}/send-to-committee', [StaffApiClaimController::class, 'sendToCommittee'])->whereNumber('claim');
            Route::post('claims/{claim}/finalize', [StaffApiClaimController::class, 'finalize'])->whereNumber('claim');
            Route::post('claims/{claim}/cancel', [StaffApiClaimController::class, 'cancel'])->whereNumber('claim');
            Route::post('claims/{claim}/reopen', [StaffApiClaimController::class, 'reopen'])->whereNumber('claim');

            Route::middleware('api.feature:surveyor')->prefix('survey')->group(function () {
                Route::post('claims/{claim}/take', [SurveyController::class, 'take'])->whereNumber('claim');
                Route::post('claims/{claim}/documents', [SurveyController::class, 'uploadDocuments'])->whereNumber('claim');
                Route::post('claims/{claim}/complete', [SurveyController::class, 'complete'])->whereNumber('claim');
            });

            Route::middleware('api.feature:liability_guide')->group(function () {
                Route::put('claims/{claim}/liability-guide', [LiabilityGuideController::class, 'update'])->whereNumber('claim');
                Route::post('claims/{claim}/liability-guide/reopen', [LiabilityGuideController::class, 'reopen'])->whereNumber('claim');
            });

            Route::middleware('api.feature:committee')->prefix('committee')->group(function () {
                Route::post('claims/{claim}/documents', [CommitteeController::class, 'uploadDocuments'])->whereNumber('claim');
                Route::post('claims/{claim}/decide', [CommitteeController::class, 'decide'])->whereNumber('claim');
            });
        });
    });

    Route::prefix('agent')->middleware(['auth:sanctum', 'api.actor:agent', 'api.feature:intermediary', 'throttle:api'])->group(function () {
        Route::get('policies', [AgentApiClaimController::class, 'policies']);
        Route::get('policies/{policy}', [AgentApiClaimController::class, 'policy'])->whereNumber('policy');
        Route::get('claims', [AgentApiClaimController::class, 'index']);
        Route::get('claims/{claim}', [AgentApiClaimController::class, 'show'])->whereNumber('claim')->name('api.v1.agent.claims.show');
        Route::get('documents/{document}', [AgentApiClaimController::class, 'document'])->whereNumber('document')->name('api.v1.agent.documents.show');

        Route::middleware('throttle:api-writes')->group(function () {
            Route::post('claims', [AgentApiClaimController::class, 'store'])->name('api.v1.agent.claims.store');
            Route::put('claims/{claim}', [AgentApiClaimController::class, 'update'])->whereNumber('claim')->name('api.v1.agent.claims.update');
            Route::post('claims/{claim}/documents', [AgentApiClaimController::class, 'uploadDocuments'])->whereNumber('claim');
            Route::delete('claims/{claim}/documents/{document}', [AgentApiClaimController::class, 'destroyDocument'])->whereNumber('claim')->whereNumber('document');
            Route::post('claims/{claim}/respond-info', [AgentApiClaimController::class, 'respondInfo'])->whereNumber('claim');
            Route::post('claims/{claim}/cancel', [AgentApiClaimController::class, 'cancel'])->whereNumber('claim');
        });
    });
});
