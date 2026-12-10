<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class ProductsController extends Controller
{
    public function getProducts(){
        $skip = 0;
        $limit = 50;
        $filePath = storage_path('app/public/products.json');
        $file = fopen($filePath, "w");
        $url = 'https://dummyjson.com/products';
        $response = $this->makeApiRequest($skip, $limit, $url);

        while($skip < $response['total']){
            $response = $this->makeApiRequest($skip, $limit);
            $skip += $limit;
            fwrite($file, json_encode($response, JSON_UNESCAPED_UNICODE));
        }
        fclose($file);
    }

    public function getOrders()
    {
        $skip = 0;
        $limit = 50;
        $filePath = storage_path('app/public/orders.json');
        $file = fopen($filePath, "w");
        $url = 'https://dummyjson.com/orders';
        $response = $this->makeApiRequest($skip, $limit, $url);

        while($skip < $response['total']){
            $response = $this->makeApiRequest($skip, $limit);
            $skip += $limit;
            fwrite($file, json_encode($response, JSON_UNESCAPED_UNICODE));
        }
        fclose($file);


    }
    private function makeApiRequest(int $limit, int $skip, $url)
    {
        $response = Http::get($url,[
            'limit' => $limit,
            'skip' => $skip,
        ]);
        return json_decode($response,true);

    }
}
