<?php

namespace Modules\Page\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use Modules\Page\Models\Page;
use Illuminate\Http\Request;
use Yajra\DataTables\DataTables;
use Modules\Page\Http\Requests\PageRequest;
use App\Traits\ModuleTrait;
class PagesController extends Controller
{
    protected string $exportClass = '\App\Exports\PageExport';

    use ModuleTrait {
        initializeModuleTrait as private traitInitializeModuleTrait;
    }

    public function __construct()
    {
        $this->traitInitializeModuleTrait(
            'page.title', // module title
            'pages', // module name
            'fa-solid fa-clipboard-list' // module icon
        );
    }

    /**
     * Display a listing of the resource.
     *
     * @return Response
     */


    public function index(Request $request)
    {
        $this->requireModernCms();
    }

    public function bulk_action(Request $request)
    {
        $this->requireModernCms();
    }

    public function update_status(Request $request, Page $id)
    {
        $this->requireModernCms();
    }
    public function index_data(Datatables $datatable, Request $request)
    {
        $query = Page::query()->withTrashed();
        $filter = $request->filter;
        if (isset($filter['name'])) {
            $query->where('name', $filter['name']);
        }
        if (isset($filter['column_status'])) {
            $query->where('status', $filter['column_status']);
        }
        return $datatable->eloquent($query)
            ->editColumn('name', fn($data) => $data->name)
            ->addColumn('check', function ($data) {
                if (in_array($data->slug, ['privacy-policy', 'terms-conditions'])) {
                    return '';
                }
                return '<input type="checkbox" class="form-check-input select-table-row"  id="datatable-row-' . $data->id . '"  name="datatable_ids[]" value="' . $data->id . '" data-type="pages" onclick="dataTableRowCheck(' . $data->id . ',this)">';
            })
            ->addColumn('action', function ($data) {
                return view('page::backend.pages.action', compact('data'));
            })
            ->editColumn('status', function ($row) {
                if (in_array($row->slug, ['privacy-policy', 'terms-conditions'])) {
                    return '';
                }
                $checked = $row->status ? 'checked="checked"' : '';
                $disabled = $row->trashed() ? 'disabled' : '';

                return '
                <div class="form-check form-switch ">
                    <input type="checkbox" data-url="' . route('backend.pages.update_status', $row->id) . '"
                           data-token="' . csrf_token() . '" class="switch-status-change form-check-input"
                           id="datatable-row-' . $row->id . '" name="status" value="' . $row->id . '"
                           ' . $checked . ' ' . $disabled . '>
                </div>
            ';
            })
            ->editColumn('updated_at', function ($data) {
                $diff = \Carbon\Carbon::now()->diffInHours($data->updated_at);
                return $diff < 25 ? $data->updated_at->diffForHumans() : $data->updated_at->isoFormat('llll');
            })
            ->rawColumns(['action', 'status', 'check'])
            ->orderColumns(['id'], '-:column $1')
            ->make(true);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  Request  $request
     * @return Response
     */

    public function create()
    {
        $this->requireModernCms();
    }


    public function page(string $slug)
    {
        $this->requireModernCms();
    }

    public function store(PageRequest $request)
    {
        $this->requireModernCms();
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return Response
     */


    public function edit(int $id)
    {
        $this->requireModernCms();
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  Request  $request
     * @param  int  $id
     * @return Response
     */
    public function update(PageRequest $request, Page $page)
    {
        $this->requireModernCms();
    }
    public function show(string $slug, Request $request)
    {
        $this->requireModernCms();
    }
    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return Response
     */

    public function destroy(int $id)    
    {
        $this->requireModernCms();

    }

    public function restore(int $id)    
    {
        $this->requireModernCms();
    }

    public function forceDelete(int $id)    
    {
        $this->requireModernCms();
    }

    private function requireModernCms(): never
    {
        abort(410, 'Static pages are managed through the authenticated administration CMS revision workflow.');
    }
}
