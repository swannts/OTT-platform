<?php

namespace Modules\LiveTV\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\LiveTV\Models\LiveTvCategory;
use Modules\LiveTV\Transformers\LiveTvCategoryResource;
use Modules\LiveTV\Models\LiveTvChannel;
use Modules\LiveTV\Transformers\LiveTvCategoryResourceV2;
use Modules\LiveTV\Transformers\LiveTvCategoryResourceV3;
use Modules\LiveTV\Transformers\LiveTvChannelResource;
use Modules\LiveTV\Transformers\LiveTvChannelResourceV3;
use Modules\LiveTV\Transformers\LiveTvChannelDetailsResource;
use Modules\LiveTV\Transformers\LiveTvChannelDetailsResourceV3;
use Modules\Subscriptions\Models\Subscription;
use Modules\Frontend\Models\PayPerView;
use App\Models\MobileSetting;
use App\Services\Cache\SubscriptionEntitlementCache;
use Modules\Banner\Models\Banner;

class LiveTVsController extends Controller
{
    public function liveTvCategoryList(Request $request){

        $perPage = $request->input('per_page', 10);
        $category_list = LiveTvCategory::query();

        if ($request->has('search')) {
            $searchTerm = $request->search;
            $category_list->where(function ($query) use ($searchTerm) {
                $query->where('name', 'like', "%{$searchTerm}%");
            });
        }

        $category_list =$category_list->where('status',1);

        $category = $category_list->orderBy('updated_at', 'desc');
        $category = $category->paginate($perPage);

        $responseData = LiveTvCategoryResource::collection($category);

        return ApiResponse::success($responseData, __('livetv.livetv_category_list'), 200);
    }

    public function liveTvDashboard(Request $request){

        $channelData = LiveTvChannel::with('TvCategory','plan','TvChannelStreamContentMappings')->where('status',1)->orderBy('updated_at', 'desc')->take(6)->get();
        $categoryData = LiveTvCategory::with('tvChannels')->where('status',1)->orderBy('updated_at', 'desc')->get();

        $responseData['slider'] = LiveTvChannelResource::collection($channelData);
        $responseData['category_data'] = LiveTvCategoryResource::collection($categoryData);

        return ApiResponse::success($responseData, __('livetv.livetv_dashboard'), 200);
    }

    public function liveTvDetails(Request $request){
        $validated = $request->validate(['channel_id' => 'required|string']);
        $channelData = LiveTvChannel::where('id', $validated['channel_id'])->with('TvCategory','plan','TvChannelStreamContentMappings')->first();
        if (! $channelData) {
            return ApiResponse::error('Live TV channel not found.', 404);
        }

        $responseData = new LiveTvChannelDetailsResource($channelData);

        return ApiResponse::success($responseData, __('livetv.livetv_details'), 200);
    }


    public function liveTvDetailsV3(Request $request){
        $validated = $request->validate(['channel_id' => 'required|string']);

        $device_type = getDeviceType($request);

        $channelId = $validated['channel_id'];
        if (! LiveTvChannel::whereKey($channelId)->exists()) {
            return ApiResponse::error('Live TV channel not found.', 404);
        }
        $userId = auth()->id();

        $cacheKey = 'livetv_details_v3_'. md5(json_encode([
            'channel_id' => $channelId,
            'user_id' => $userId,
            'subscription_entitlement_version' => SubscriptionEntitlementCache::versionFor($userId),
            'device_type' => $device_type
        ]));

        $cachedResult = cacheApiResponse($cacheKey, 300, function () use ($request, $channelId, $userId, $device_type) {
           $channelData = LiveTvChannel::where('id', $channelId)->with('TvCategory','plan','TvChannelStreamContentMappings')->first();
           $channelData['video_qualities'] = $channelData ? [[
                    'url_type' => $channelData['TvChannelStreamContentMappings']['stream_type'],
                    'url'      => $channelData['TvChannelStreamContentMappings']['stream_type'] == 'Embedded' ? $channelData['TvChannelStreamContentMappings']['embedded'] : $channelData['TvChannelStreamContentMappings']['server_url'],
                ]] : [];
            if ($userId) {
                $getDeviceTypeData = Subscription::checkPlanSupportDevice($userId, $device_type);
                $deviceTypeResponse = json_decode($getDeviceTypeData->getContent(), true);
                $userLevel = Subscription::select('plan_id')->where(['user_id' => $userId, 'status' => 'active'])->latest()->first();
                $userPlanId = $userLevel->plan_id ?? 0;
                $channelData = setContentAccess($channelData, $userId, $userPlanId);

            } else {
                $getDeviceTypeData = Subscription::checkPlanSupportDevice(null, $device_type);
                $deviceTypeResponse = json_decode($getDeviceTypeData->getContent(), true);
                $userPlanId = 0;
                $channelData = setContentAccess($channelData, null, $userPlanId);
            }

            $isSupported = !empty($deviceTypeResponse['isDeviceSupported']);
            $channelData['isDeviceSupported'] = $isSupported ? 1 : 0;
            $channelData->isDeviceSupported = $isSupported ? 1 : 0;

            if (!$channelData->has_content_access || !$isSupported) {
                $channelData['video_qualities'] = [];
            }

            $channelData['poster_image'] =  $device_type == 'tv' ? $channelData->poster_tv_url : $channelData->poster_url ?? null;
            // Get more items and apply setContentAccess to each
            $moreItems = LiveTvChannel::where('category_id', $channelData->category_id)->where('deleted_at', null)->where('status',1)->get()->except($channelData->id);

            // Apply setContentAccess to each item in moreItems
            $moreItems = $moreItems->map(function ($item) use ($userId, $userPlanId, $deviceTypeResponse, $device_type) {
                $itemData = [
                    'id' => $item->id,
                    'access' => $item->access,
                    'plan_id' => $item->plan_id,
                ];
                $itemData = setContentAccess($itemData, $userId, $userPlanId);

                // Add the processed data to the item
                $item->has_content_access = $itemData['has_content_access'];
                $item->required_plan_level = $itemData['required_plan_level'];
                $item->isDeviceSupported = $deviceTypeResponse['isDeviceSupported'] == true ? 1 : 0;
                $item->poster_image = $device_type == 'tv' ? setBaseUrlWithFileName($item->poster_tv_url, 'image', 'livetv') : setBaseUrlWithFileName($item->poster_url, 'image', 'livetv') ?? null;

                return $item;
            });

            $channelData['moreItems'] = $moreItems;
            $responseData = new LiveTvChannelDetailsResourceV3($channelData);
            return $responseData;
        });

        return ApiResponse::success($cachedResult['data'], __('livetv.livetv_details'), 200);
    }

    public function channelList(Request $request){
        $userPlanLevel = (int) (auth()->user()?->subscriptionPackage?->level ?? 0);

        $channelData = LiveTvChannel::with('TvCategory','plan','TvChannelStreamContentMappings')->where('status',1)->orderBy('updated_at', 'desc');
        if(!empty($request->category_id)){
            $channelData = $channelData->where('category_id',$request->category_id);
        }
        if ($request->has('is_ajax') && $request->is_ajax == 1) {
            $perPage = $request->input('per_page', 12);
            $channel =$channelData->paginate($perPage);
            $html = '';
            $channel->each(function($channelItem) use ($userPlanLevel) {
                $isPaid       = $channelItem->access == 'paid';
                $planLevel = $channelItem->plan->level ?? 0;
                $showPremiumBadge = $isPaid && ($userPlanLevel < $planLevel);
                $channelItem['show_premium_badge'] =  $showPremiumBadge;
            });
            $channelList = LiveTvChannelResource::collection($channel);

            foreach ($channelList->toArray($request) as $index => $value) {
                $html .= view('frontend::components.card.card_tvchannel', [
                    'value' => $value,
                ])->render();
            }
            $hasMore =  $channel->hasMorePages();

            return ApiResponse::success(
                null,
                __('movie.search_list'),
                200,
                ['html' => $html, 'hasMore' => $hasMore]
            );
        }else{
            $channelData=  $channelData->get();
            $responseData['channel'] = LiveTvChannelResource::collection($channelData);
            return ApiResponse::success($responseData, __('livetv.channel_list'), 200);
        }

    }

    public function channelListV3(Request $request){
        
        $userId = !empty($request->user_id) ? $request->user_id : null;
        $profile_id = getCurrentProfile($userId, $request);
        $device_type = getDeviceType($request);
        $perPage = $request->input('per_page', 10);
        $cacheKey = 'channel_list_v3_'. md5(json_encode([
            'user_id' => $userId,
            'subscription_entitlement_version' => SubscriptionEntitlementCache::versionFor($userId),
            'device_type' => $device_type,
            'profile_id' => $profile_id,
            'category_id' => $request->category_id ?? null,
            'is_ajax' => $request->is_ajax ?? 0,
            'page' => $request->page ?? 1,
            'per_page' => $perPage
        ]));

        $cachedResult = cacheApiResponse($cacheKey, 300, function () use ($request, $userId, $device_type, $perPage) {
            $getDeviceTypeData = Subscription::checkPlanSupportDevice($userId, $device_type);
            $deviceTypeResponse = json_decode($getDeviceTypeData->getContent(), true);
            $userLevel = Subscription::select('plan_id')->where(['user_id' => $userId, 'status' => 'active'])->latest()->first();
            $userPlanId = $userLevel->plan_id ?? 0;
            $userPlanLevel = $userLevel->plan_level ?? 0;

            $channelData = LiveTvChannel::with('TvCategory','plan','TvChannelStreamContentMappings')->where('status',1)->where('deleted_at',null)->orderBy('id', 'desc');
            if(!empty($request->category_id)){
                $channelData = $channelData->where('category_id',$request->category_id);
            }
            if ($request->has('is_ajax') && $request->is_ajax == 1) {
                $channel =$channelData->paginate($perPage);

                // Process channel data to add device support and plan level info
                $channel->getCollection()->transform(function($channelItem) use ($device_type, $deviceTypeResponse, $userPlanId, $userId, $userPlanLevel) {
                    $channelItem->isDeviceSupported = $deviceTypeResponse['isDeviceSupported'] == true ? 1 : 0;
                    $channelItem->poster_image = $device_type == 'tv' ? setBaseUrlWithFileName($channelItem->poster_tv_url, 'image', 'livetv') : setBaseUrlWithFileName($channelItem->poster_url, 'image', 'livetv');
                    $channelItem = setContentAccess($channelItem, $userId, $userPlanId);
                    $channelItem->show_premium_badge = !$channelItem->access == 'free' && $channelItem->access == 'paid' && $channelItem->plan_level > $userPlanLevel;
                    return $channelItem;
                });

                $html = '';
                $channelList = LiveTvChannelResourceV3::collection($channel);

                foreach ($channelList->toArray($request) as $index => $value) {
                    $html .= view('frontend::components.card.card_tvchannel', [
                        'value' => $value,
                    ])->render();
                }
                $hasMore =  $channel->hasMorePages();

                return [
                    'html' => $html,
                    'hasMore' => $hasMore,
                    'message' => __('movie.search_list')
                ];
            }else{
                $channelData=  $channelData->paginate($perPage);
                // Process channel data to add device support and plan level info
                $channelData->transform(function($channelItem) use ($device_type, $deviceTypeResponse, $userPlanId, $userId) {
                    $channelItem->isDeviceSupported = $deviceTypeResponse['isDeviceSupported'] == true ? 1 : 0;
                    $channelItem = setContentAccess($channelItem, $userId, $userPlanId);
                    $channelItem->poster_image = $device_type == 'tv' ? setBaseUrlWithFileName($channelItem->poster_tv_url, 'image', 'livetv') : setBaseUrlWithFileName($channelItem->poster_url, 'image', 'livetv');
                    return $channelItem;
                });
                $responseData['channel'] = LiveTvChannelResourceV3::collection($channelData);
                return [
                    'data' => $responseData,
                    'message' => __('livetv.channel_list')
                ];
            }
        });

        if ($request->has('is_ajax') && $request->is_ajax == 1) {
            return ApiResponse::success(
                null,
                $cachedResult['data']['message'],
                200,
                ['html' => $cachedResult['data']['html'], 'hasMore' => $cachedResult['data']['hasMore']]
            );
        } else {
            return ApiResponse::success($cachedResult['data']['data'], $cachedResult['data']['message'], 200);
        }
    }

    public function liveTvDashboardV2(Request $request){

        $channelData =  LiveTvChannel::get_channel();

        $categoryData = LiveTvCategory::where('status',1)->orderBy('updated_at', 'desc')->get();



        $responseData['slider'] = LiveTvChannelResource::collection($channelData);


        $responseData['category_data'] = LiveTvCategoryResourceV2::collection($categoryData);

        return ApiResponse::success($responseData, __('livetv.livetv_dashboard'), 200);
    }

    public function liveTvDashboardV3(Request $request){
        $user_id = auth()->id();

        $device_type = getDeviceType($request);

        $baseCacheKey = 'livetv_dashboard_v3_'.md5(json_encode([
            'user_id' => $user_id,
            'subscription_entitlement_version' => SubscriptionEntitlementCache::versionFor($user_id),
            'device_type' => $device_type
        ]));
        
        // Check cache version to invalidate cache when LiveTV is updated/deleted
        $cacheVersionKey = 'livetv_dashboard_cache_version';
        $cacheVersion = \Illuminate\Support\Facades\Cache::get($cacheVersionKey, 0);
        $cacheKey = $baseCacheKey . '_v' . $cacheVersion;

        $cachedResult = cacheApiResponse($cacheKey, 300, function () use ($request, $user_id, $device_type) {
            // OPTIMIZATION: Initialize purchasedIds for non-user case
            $purchasedIds = [];
            
            // Check if banner is enabled in mobile settings
            $isBanner = MobileSetting::getCacheValueBySlug('banner');
            
            // Get ALL channels for category grouping (not limited to 6)
            $allChannelData = LiveTvChannel::select([
                'id','category_id','name','name_bn','plan_id','slug','description','description_bn','status','access','poster_url','poster_tv_url',
            ])
            ->with([
                'plan:id,level',
                'TvCategory:id,name',
                'TvChannelStreamContentMappings:id,tv_channel_id,stream_type'
            ])
            ->where('status',1)
            ->where('deleted_at',null)
            ->orderBy('updated_at', 'desc')
            ->get()
            ->map(function ($item) {
                $item->plan_level = optional($item->plan)->level;
                $item->category = optional($item->TvCategory)->name;
                $item->base_url = $item->poster_url;
                return $item;
            });

            // OPTIMIZATION: Select only needed columns for categories
            $categoryData = LiveTvCategory::select('id', 'name', 'file_url', 'status')
                ->where('status',1)
                ->where('deleted_at',null)
                ->orderBy('updated_at', 'desc')
                ->get();

            if ($user_id) {
                // OPTIMIZATION: Cache device support check
                $deviceTypeResponse = cache()->remember(
                    "device_support_{$user_id}_{$device_type}_v".SubscriptionEntitlementCache::versionFor($user_id),
                    600,
                    function() use ($user_id, $device_type) {
                        $getDeviceTypeData = Subscription::checkPlanSupportDevice($user_id, $device_type);
                        return json_decode($getDeviceTypeData->getContent(), true);
                    }
                );
                
                $userLevel = Subscription::select('plan_id')->where(['user_id' => $user_id, 'status' => 'active'])->latest()->first();
                $userPlanId = $userLevel->plan_id ?? 0;
                
                 $purchasedItems = PayPerView::where('user_id', $user_id)
                    ->availableForPlayback()
                    ->select('movie_id', 'type')
                    ->get();
                
                $purchasedIds = [];
                foreach ($purchasedItems as $item) {
                    if (!isset($purchasedIds[$item->type])) {
                        $purchasedIds[$item->type] = [];
                    }
                    $purchasedIds[$item->type][] = $item->movie_id;
                }
            } else {
                $deviceTypeResponse = ['isDeviceSupported' => true];
                $userPlanId = 0;
            }

            // Handle slider based on banner setting
            
            if ($isBanner == 1) {
                $bannerList = Banner::currentlyVisible()->where('banner_for', 'livetv')
                    ->where('deleted_at', null)
                    ->orderBy('id', 'asc')
                    ->limit(5)
                    ->get();

                $bannerChannelIds = $bannerList->pluck('type_id')->filter()->unique()->toArray();
                $bannerChannels = LiveTvChannel::select([
                    'id','category_id','name','name_bn','plan_id','slug','description','description_bn','status','access','poster_url','poster_tv_url',
                ])
                ->with([
                    'plan:id,level',
                    'TvCategory:id,name',
                    'TvChannelStreamContentMappings:id,tv_channel_id,stream_type'
                ])
                ->whereIn('id', $bannerChannelIds)
                ->where('status', 1)
                ->whereNull('deleted_at')
                ->get()
                ->keyBy('id');
              
                // Process banners and extract LiveTV channel data
                $sliderData = [];
                foreach ($bannerList as $banner) {
                    $livetvChannel = $bannerChannels->get($banner->type_id);
                    
                    if ($livetvChannel) {
                        // Map channel data similar to allChannelData
                        $livetvChannel->plan_level = optional($livetvChannel->plan)->level;
                        $livetvChannel->category = optional($livetvChannel->TvCategory)->name;
                        $livetvChannel->base_url = $livetvChannel->poster_url;
                        
                        $livetvChannel->user_id = $user_id;
                        $livetvChannel->isDeviceSupported = $deviceTypeResponse['isDeviceSupported'] == true ? 1 : 0;
                        $livetvChannel = setContentAccess($livetvChannel, $user_id, $userPlanId, $purchasedIds ?? []);
                        $livetvChannel->poster_image = $device_type == 'tv' 
                            ? setBaseUrlWithFileName($banner->poster_tv_url, 'image', 'banner') 
                            : setBaseUrlWithFileName($banner->poster_url, 'image', 'banner');
                        
                        $sliderData[] = $livetvChannel;
                    }
                }
                
                $responseData['slider'] = LiveTvChannelResourceV3::collection(collect($sliderData));
            } else {
                // Banner is disabled, return empty array
                $responseData['slider'] = [];
            }

            // OLD CODE - Commented out (using banners instead)
            // // Get 6 channels for slider
            // $sliderChannelData = LiveTvChannel::get_channel();
            // // Process slider channels (6 channels)
            // $sliderChannelData->each(function ($channel) use ($user_id, $userPlanId, $deviceTypeResponse, $device_type, $purchasedIds) {
            //     $channel->user_id = $user_id;
            //     $channel->isDeviceSupported = $deviceTypeResponse['isDeviceSupported'] == true ? 1 : 0;
            //     // OPTIMIZATION: Pass purchasedIds to setContentAccess
            //     $channel = setContentAccess($channel, $user_id, $userPlanId, $purchasedIds ?? []);
            //     $channel->poster_image =  $device_type == 'tv' ? setBaseUrlWithFileName($channel->poster_tv_url, 'image', 'livetv') : setBaseUrlWithFileName($channel->poster_url , 'image', 'livetv');
            // });
            // $responseData['slider'] = LiveTvChannelResourceV3::collection($sliderChannelData);

            // Process ALL channels for category grouping
            $allChannelData->each(function ($channel) use ($user_id, $userPlanId, $deviceTypeResponse, $device_type, $purchasedIds) {
                $channel->user_id = $user_id;
                $channel->isDeviceSupported = $deviceTypeResponse['isDeviceSupported'] == true ? 1 : 0;
                // OPTIMIZATION: Pass purchasedIds to setContentAccess
                $channel = setContentAccess($channel, $user_id, $userPlanId, $purchasedIds ?? []);
                $channel->poster_image =  $device_type == 'tv' ? setBaseUrlWithFileName($channel->poster_tv_url, 'image', 'livetv') : setBaseUrlWithFileName($channel->poster_url , 'image', 'livetv');
            });

            // Group ALL channels by category for easy access
            $channelsByCategory = $allChannelData->groupBy('category_id');

            $categoryData->each(function ($category) use ($user_id, $userPlanId, $deviceTypeResponse, $device_type, $channelsByCategory, $purchasedIds) {
                    $category->user_id = $user_id;
                    $category->isDeviceSupported = $deviceTypeResponse['isDeviceSupported'] == true ? 1 : 0;
                    // OPTIMIZATION: Pass purchasedIds to setContentAccess
                    $category = setContentAccess($category, $user_id, $userPlanId, $purchasedIds ?? []);
                    $category->posterImage =  setBaseUrlWithFileName($category->file_url ?? null) ;
                    // Get all channels for this category from ALL channels (not just 6)
                    $categoryChannels = $channelsByCategory->get($category->id, collect());
                    // Ensure it's a collection and reset keys
                    $category->processed_channels = $categoryChannels->values();
                });

            $responseData['category_data'] = LiveTvCategoryResourceV3::collection($categoryData);

            return $responseData;
        });

        return ApiResponse::success($cachedResult['data'], __('livetv.livetv_dashboard'), 200);
    }

    public function publicSchedules(Request $request)
    {
        $filters = $request->validate([
            'channel_id' => ['sometimes', 'string', 'max:64'],
        ]);

        $query = DB::table('live_tv_program_schedules as schedules')
            ->join('live_tv_channel as channels', 'channels.id', '=', 'schedules.channel_id')
            ->whereNull('channels.deleted_at')
            ->where('channels.status', 1)
            ->whereIn('schedules.status', ['scheduled', 'live'])
            ->where('schedules.ends_at', '>=', now('UTC'))
            ->select([
                'schedules.id',
                'schedules.channel_id',
                'channels.name as channel_name',
                'schedules.title',
                'schedules.title_bn',
                'schedules.description',
                'schedules.description_bn',
                'schedules.program_type',
                'schedules.status',
                'schedules.starts_at',
                'schedules.ends_at',
            ])
            ->orderBy('schedules.starts_at');

        if (! empty($filters['channel_id'])) {
            $query->where('schedules.channel_id', $filters['channel_id']);
        }

        return ApiResponse::success($query->limit(200)->get(), __('livetv.channel_list'), 200);
    }
}
